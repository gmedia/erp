<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Exceptions\ApiErrorException;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\User;
use App\Services\StockPostingService;
use Illuminate\Support\Facades\DB;

/**
 * Pembatalan / void pesanan POS native ber-SoD (T6C-POS-PR9, #1260; blueprint §5.4 Masalah 2).
 *
 * `open_bill` dibatalkan langsung oleh kasir karena belum ada stok keluar maupun jurnal GL.
 * Pesanan `completed` hanya boleh di-void oleh supervisor berbeda user (dan berbeda dari kasir
 * pesanan) yang memegang izin `pos.order.approve_void_refund`. Void membalik jurnal penjualan & HPP,
 * menutup kliring `21160` untuk varians stok yang masih `pending_review`, memulihkan stok fisik
 * teralokasi sebagai movement `pos_return`, dan menurunkan kas diharapkan shift aktif bila penjualan
 * asal tunai. Seluruh nominal dihitung BCMath (tanpa cast float).
 */
class VoidPosOrderAction
{
    public const CLEARING_ACCOUNT_CODE = '21160';

    public const COGS_ACCOUNT_CODE = '51000';

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly StockPostingService $stock,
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

            if (PosRefund::query()->where('pos_order_id', $locked->id)->exists()) {
                throw ApiErrorException::translated(409, 'pos.order_already_refunded', 'pos.order_already_refunded');
            }

            $supervisor = $this->assertSupervisor($locked, $actor, $supervisor);

            $postingDate = $this->resolvePostingDate->execute(now(), (int) $terminal->company_id);

            if ($postingDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            $this->reverseDocumentJournal->execute(
                $locked,
                $locked->order_number,
                "POS Void {$locked->order_number}",
                $postingDate,
                journalEntryId: $locked->sales_journal_entry_id,
            );

            if ($locked->cogs_journal_entry_id !== null) {
                $this->reverseDocumentJournal->execute(
                    $locked,
                    $locked->order_number,
                    "POS Void COGS {$locked->order_number}",
                    $postingDate,
                    journalEntryId: $locked->cogs_journal_entry_id,
                );
            }

            $this->closePendingVariances($locked, $postingDate, (int) $supervisor->id);

            $locked->forceFill([
                'status' => PosOrder::STATUS_VOIDED,
                'voided_by_user_id' => $supervisor->id,
                'void_reason' => $reason,
            ])->save();

            $this->stock->postPosVoidReturn($locked->refresh(), (int) $supervisor->id);
            $this->reduceExpectedCash($locked, $terminal);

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

    private function assertSupervisor(PosOrder $order, User $actor, ?User $supervisor): User
    {
        if ($supervisor === null
            || (int) $supervisor->id === (int) $actor->id
            || (int) $supervisor->id === (int) $order->cashier_user_id) {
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
     * liabilitas kliring tidak menggantung, lalu menandai varians tidak lagi pending.
     */
    private function closePendingVariances(PosOrder $order, string $postingDate, int $supervisorId): void
    {
        $variances = $order->stockVariances()
            ->where('status', PosStockVariance::STATUS_PENDING_REVIEW)
            ->lockForUpdate()
            ->get();

        if ($variances->isEmpty()) {
            return;
        }

        $provisional = '0.00';

        foreach ($variances as $variance) {
            $provisional = bcadd($provisional, (string) $variance->provisional_cogs_amount, 2);
        }

        $journalId = null;

        if (bccomp($provisional, '0.00', 2) > 0) {
            $clearing = $this->resolveControlAccount->execute(self::CLEARING_ACCOUNT_CODE, $postingDate);
            $cogs = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $postingDate);
            $memo = "POS Void {$order->order_number}";

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $postingDate,
                'reference' => $order->order_number,
                'description' => "POS Void Inventory Clearing {$order->order_number}",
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

        foreach ($variances as $variance) {
            $variance->forceFill([
                'status' => PosStockVariance::STATUS_VOIDED,
                'resolution_journal_entry_id' => $journalId,
                'resolved_by' => $supervisorId,
                'resolved_at' => now(),
                'notes' => 'POS order voided',
            ])->save();
        }
    }

    /**
     * Kas fisik yang diterima kasir saat penjualan tunai (bruto tunai dikurangi kembalian) ditarik
     * kembali dari kas diharapkan shift aktif.
     */
    private function reduceExpectedCash(PosOrder $order, PosTerminal $terminal): void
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

        $shift = PosShift::query()
            ->where('pos_terminal_id', $terminal->id)
            ->where('status', PosShift::STATUS_OPEN)
            ->lockForUpdate()
            ->first();

        if ($shift === null) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcsub((string) $shift->expected_cash_amount, $cashNet, 2),
        ])->save();
    }
}
