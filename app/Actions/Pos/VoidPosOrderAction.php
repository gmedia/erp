<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\User;
use App\Services\StockPostingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pembatalan / void pesanan POS native ber-SoD (T6C-POS-PR9, #1260; blueprint §5.4 Masalah 2).
 *
 * `open_bill` dibatalkan langsung oleh kasir karena belum ada stok keluar maupun jurnal GL.
 * Pesanan `completed` hanya boleh di-void oleh supervisor berbeda user (dan berbeda dari kasir
 * pesanan) yang memegang izin `pos.order.approve_void_refund`. Void menolak pesanan ber-Faktur
 * Pajak/CoreTax maupun yang periode pembukuannya sudah tutup (wajib Nota Retur/refund di periode
 * terbuka), membalik jurnal penjualan & HPP, menutup kliring `21160` untuk varians stok yang masih
 * `pending_review`, memulihkan stok fisik teralokasi sebagai movement `pos_return`, dan menurunkan
 * kas diharapkan shift aktif. Seluruh nominal dihitung BCMath (tanpa cast float).
 */
class VoidPosOrderAction
{
    public const COGS_ACCOUNT_CODE = '51000';

    private const SECURITY_EVENT_SELF_APPROVAL = 'pos_void_refund_self_approval_forbidden';

    private const SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED = 'pos_void_refund_supervisor_unauthorized';

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly StockPostingService $stock,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly RecordSecurityLogAction $securityLogs,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, PosOrder $order, array $data, User $actor, ?User $supervisor): PosOrder
    {
        return DB::transaction(function () use ($terminal, $order, $data, $actor, $supervisor): PosOrder {
            $locked = PosOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertTerminalScope($terminal, $locked);

            $reason = trim((string) $data['reason']);

            if ($locked->status === PosOrder::STATUS_OPEN_BILL) {
                $locked->forceFill([
                    'status' => PosOrder::STATUS_CANCELLED,
                    'voided_by_user_id' => $actor->id,
                    'void_reason' => $reason,
                ])->save();

                return $locked->refresh();
            }

            if ($locked->status !== PosOrder::STATUS_COMPLETED) {
                throw ApiErrorException::translated(409, 'pos.order_not_voidable', 'pos.order_not_voidable');
            }

            $this->assertTaxAndPeriodVoidable($terminal, $locked);

            $hasReconciledVariance = $locked->stockVariances()
                ->whereNotIn('status', [PosStockVariance::STATUS_PENDING_REVIEW, PosStockVariance::STATUS_VOIDED])
                ->orderBy('id')
                ->lockForUpdate()
                ->exists();

            if ($hasReconciledVariance) {
                throw ApiErrorException::translated(409, 'pos.order_not_voidable', 'pos.order_not_voidable');
            }

            if (PosRefund::query()->where('pos_order_id', $locked->id)->exists()) {
                throw ApiErrorException::translated(409, 'pos.order_already_refunded', 'pos.order_already_refunded');
            }

            $supervisor = $this->assertSupervisor($terminal, $locked, $actor, $supervisor);

            $postingDate = $this->resolvePostingDate->execute(now(), (int) $terminal->company_id);

            if ($postingDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            // Urutan lock konsisten: PosOrder -> PosShift -> PosStockVariance (id ascending).
            $shift = PosShift::query()
                ->where('pos_terminal_id', $terminal->id)
                ->where('status', PosShift::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if ($shift === null) {
                throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
            }

            $this->reverseDocumentJournal->execute(
                $locked,
                $locked->order_number,
                __('accounting_posting.journal_description_pos_void', [
                    'number' => $locked->order_number,
                ]),
                $postingDate,
                journalEntryId: $locked->sales_journal_entry_id,
            );

            $cogsReversal = $locked->cogs_journal_entry_id !== null
                ? $this->reverseDocumentJournal->execute(
                    $locked,
                    $locked->order_number,
                    __('accounting_posting.journal_description_pos_void_cogs', [
                        'number' => $locked->order_number,
                    ]),
                    $postingDate,
                    journalEntryId: $locked->cogs_journal_entry_id,
                )
                : null;

            $this->closePendingVariances($locked, $postingDate, (int) $supervisor->id, $cogsReversal);

            $locked->forceFill([
                'status' => PosOrder::STATUS_VOIDED,
                'voided_by_user_id' => $supervisor->id,
                'void_reason' => $reason,
            ])->save();

            $this->stock->postPosVoidReturn($locked->refresh(), (int) $supervisor->id, $postingDate);
            $this->reduceExpectedCash($shift, $locked);

            return $locked->refresh();
        });
    }

    private function assertTerminalScope(PosTerminal $terminal, PosOrder $order): void
    {
        if ((int) $order->company_id !== (int) $terminal->company_id
            || (int) $order->branch_id !== (int) $terminal->branch_id) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }
    }

    /**
     * Pesanan yang sudah ber-Faktur Pajak / diekspor CoreTax / periode pembukuannya tutup tidak boleh
     * di-void; gunakan Nota Retur/refund di periode terbuka agar tidak memicu 422 lintas CoaVersion.
     */
    private function assertTaxAndPeriodVoidable(PosTerminal $terminal, PosOrder $order): void
    {
        if ($order->tax_invoice_id !== null
            || $order->coretax_export_batch_id !== null
            || $order->tax_status === PosOrder::TAX_STATUS_EXPORTED) {
            throw ApiErrorException::translated(409, 'pos.order_not_voidable', 'pos.order_not_voidable');
        }

        $postingDate = Carbon::parse($order->effective_posting_date);
        $fiscalYear = FiscalYear::query()
            ->whereHas('activeCoaVersion')
            ->where('start_date', '<=', $postingDate->toDateString())
            ->where('end_date', '>=', $postingDate->toDateString())
            ->first();

        if ($fiscalYear === null || $fiscalYear->status !== 'open') {
            throw ApiErrorException::translated(409, 'pos.order_not_voidable', 'pos.order_not_voidable');
        }

        if ($this->periodGuard->isLocked((int) $fiscalYear->id, $postingDate, (int) $terminal->company_id)) {
            throw ApiErrorException::translated(409, 'pos.order_not_voidable', 'pos.order_not_voidable');
        }
    }

    private function assertSupervisor(PosTerminal $terminal, PosOrder $order, User $actor, ?User $supervisor): User
    {
        if ($supervisor === null) {
            $this->securityLogs->execute(
                self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                userId: (int) $actor->id,
                attemptedEmail: (string) $actor->email,
                metadata: [
                    'channel' => 'pos',
                    'pos_terminal_id' => (int) $terminal->id,
                    'pos_order_id' => (int) $order->id,
                ],
            );

            throw ApiErrorException::translated(
                403,
                'pos.void_refund_supervisor_unauthorized',
                'pos.void_refund_supervisor_unauthorized',
            );
        }

        if ((int) $supervisor->id === (int) $actor->id || (int) $supervisor->id === (int) $order->cashier_user_id) {
            $this->securityLogs->execute(
                self::SECURITY_EVENT_SELF_APPROVAL,
                userId: (int) $supervisor->id,
                attemptedEmail: (string) $supervisor->email,
                metadata: [
                    'channel' => 'pos',
                    'pos_terminal_id' => (int) $terminal->id,
                    'pos_order_id' => (int) $order->id,
                ],
            );

            throw ApiErrorException::translated(
                403,
                'pos.void_refund_self_approval_forbidden',
                'pos.void_refund_self_approval_forbidden',
            );
        }

        return $supervisor;
    }

    /**
     * Varians stok `pending_review` menahan kliring `21160`; void membalik porsi itu ke HPP agar
     * liabilitas kliring tidak menggantung, lalu menandai varians tidak lagi pending. Bila jurnal HPP
     * asal juga mengkredit `21160` (provisional COGS), pembalikannya sudah men-debit kliring tersebut
     * sehingga nominal itu dikurangkan agar `21160` tidak terbalik dua kali.
     */
    private function closePendingVariances(
        PosOrder $order,
        string $postingDate,
        int $supervisorId,
        ?JournalEntry $cogsReversal,
    ): void {
        $variances = $order->stockVariances()
            ->where('status', PosStockVariance::STATUS_PENDING_REVIEW)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($variances->isEmpty()) {
            return;
        }

        $provisional = '0.00';

        foreach ($variances as $variance) {
            $provisional = bcadd($provisional, (string) $variance->provisional_cogs_amount, 2);
        }

        $clearing = $this->resolveControlAccount->resolveEntryDateSettingAccount(
            'pos_inventory_shortage_clearing_account_id',
            $postingDate,
            'accounting.gl_setting_not_configured',
        );

        $alreadyReversed = $this->reversedClearingDebit($cogsReversal, $clearing->id, (string) $clearing->code);
        $provisional = bcsub($provisional, $alreadyReversed, 2);
        $provisional = bccomp($provisional, '0.00', 2) < 0 ? '0.00' : $provisional;

        $journalId = null;

        if (bccomp($provisional, '0.00', 2) > 0) {
            $cogs = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $postingDate);
            $memo = "POS Void {$order->order_number}";

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $postingDate,
                'reference' => $order->order_number,
                'description' => __('accounting_posting.journal_description_pos_void_inventory_clearing', [
                    'number' => $order->order_number,
                ]),
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PosOrder::class,
                'source_id' => $order->id,
                'branch_id' => (int) $order->branch_id,
                'lines' => [
                    [
                        'account_id' => $clearing->id,
                        'branch_id' => (int) $order->branch_id,
                        'debit' => $provisional,
                        'credit' => '0.00',
                        'memo' => $memo,
                    ],
                    [
                        'account_id' => $cogs->id,
                        'branch_id' => (int) $order->branch_id,
                        'debit' => '0.00',
                        'credit' => $provisional,
                        'memo' => $memo,
                    ],
                ],
            ]);

            $journalId = $journal->id;
        }

        $resolutionJournalId = $journalId ?? $cogsReversal?->id;

        foreach ($variances as $variance) {
            $variance->forceFill([
                'status' => PosStockVariance::STATUS_VOIDED,
                'resolution_journal_entry_id' => $resolutionJournalId,
                'resolved_by' => $supervisorId,
                'resolved_at' => now(),
                'notes' => 'POS order voided',
            ])->save();
        }
    }

    /**
     * Nominal debit kliring pada jurnal pembalik HPP (hasil pembalikan kredit provisional `21160`).
     */
    private function reversedClearingDebit(?JournalEntry $reversal, int $clearingAccountId, string $clearingCode): string
    {
        if ($reversal === null) {
            return '0.00';
        }

        $total = '0.00';

        /** @var Collection<int, JournalEntryLine> $lines */
        $lines = $reversal->lines()->with('account')->get();

        foreach ($lines as $line) {
            $isClearing = (int) $line->account_id === $clearingAccountId
                || (string) $line->account->code === $clearingCode;

            if ($isClearing) {
                $total = bcadd($total, (string) $line->debit, 2);
            }
        }

        return $total;
    }

    /**
     * Kas fisik yang diterima kasir saat penjualan tunai (bruto tunai dikurangi kembalian) ditarik
     * kembali dari kas diharapkan shift aktif yang sudah dikunci.
     */
    private function reduceExpectedCash(PosShift $shift, PosOrder $order): void
    {
        $cash = '0.00';

        foreach ($order->payments()->get() as $payment) {
            if ($payment->payment_method === PosPayment::METHOD_CASH) {
                $cash = bcadd($cash, (string) $payment->amount, 2);
            }
        }

        $cashNet = bcsub($cash, (string) $order->change_amount, 2);

        if (bccomp($cashNet, '0.00', 2) <= 0) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcsub((string) $shift->expected_cash_amount, $cashNet, 2),
        ])->save();
    }
}
