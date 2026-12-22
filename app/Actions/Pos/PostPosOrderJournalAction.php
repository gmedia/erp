<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\PaymentIntent;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosTerminal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Jurnal penjualan & HPP pesanan POS native (T6C-POS-PR7, #1256; blueprint §5.4 Masalah 2).
 *
 * Seluruh akun GL di-resolve terhadap `effective_posting_date` lewat ResolveControlAccountAction agar
 * rollover tahun fiskal / `CoaVersion` baru tidak pernah memicu `422 line_account_outside_coa`:
 *
 *   Dr 11140 Kas laci POS            (kas tunai bersih `paid_cash - change_amount`)
 *   Dr 11130 Payment Gateway Clearing (pembayaran non-tunai bruto, per akun target pembayaran)
 *   Dr 41900 Sales Discount          (diskon baris + nota)
 *   Dr 52220 POS Cash Shortage       (pembulatan turun)
 *   Cr 41850 POS Cash Overage        (pembulatan naik)
 *   Cr 41000 Sales Revenue           (subtotal bruto dikurangi PPN yang melekat pada harga inklusif)
 *   Cr 21300 VAT Output Payable      (PPN keluaran)
 *   Dr 52210 Payment Gateway Fee     (MDR; Cr ke akun kliring target)
 *   Dr 51000 COGS / Cr 11300 Inventory (HPP pesanan)
 *
 * Pembayaran QRIS dinamis yang masih menunggu penyedia (`payment_intents` belum settled) tidak ikut
 * dijurnal sampai pelunasan nyata tercatat. Idempoten: pesanan yang sudah punya jurnal tidak diposting ulang.
 */
class PostPosOrderJournalAction
{
    public const REVENUE_ACCOUNT_CODE = '41000';

    public const DISCOUNT_ACCOUNT_CODE = '41900';

    public const COGS_ACCOUNT_CODE = '51000';

    public const INVENTORY_ACCOUNT_CODE = '11300';

    /** @var list<string> */
    private const SETTLED_INTENT_STATUSES = [
        PaymentIntent::STATUS_SUCCEEDED,
        PaymentIntent::STATUS_PARTIALLY_PAID,
        PaymentIntent::STATUS_OVERPAID_SETTLED,
    ];

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(PosOrder $order): ?JournalEntry
    {
        if ($order->status !== PosOrder::STATUS_COMPLETED) {
            return null;
        }

        if ($order->sales_journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $order->salesJournalEntry()->first();

            return $existing;
        }

        return DB::transaction(function () use ($order): JournalEntry {
            $order->loadMissing(['items.taxRule', 'payments.paymentIntent', 'posTerminal', 'warehouse']);

            $entryDate = $order->effective_posting_date->format('Y-m-d');
            $branchId = (int) $order->branch_id;

            $salesLines = $this->salesLines($order, $entryDate, $branchId);
            $this->assertBalanced($salesLines);

            $salesJournal = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $order->order_number,
                'description' => __('accounting_posting.journal_description_pos_order', [
                    'number' => $order->order_number,
                ]),
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PosOrder::class,
                'source_id' => $order->id,
                'branch_id' => $branchId,
                'lines' => $salesLines,
            ]);

            $order->forceFill(['sales_journal_entry_id' => $salesJournal->id])->save();

            if (bccomp((string) $order->cogs_total, '0.00', 2) > 0) {
                $cogsAccount = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $entryDate);
                $inventoryAccount = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);
                $memo = "POS COGS {$order->order_number}";

                $cogsJournal = $this->createJournalEntry->execute([
                    'entry_date' => $entryDate,
                    'reference' => $order->order_number,
                    'description' => __('accounting_posting.journal_description_pos_cogs', [
                        'number' => $order->order_number,
                    ]),
                    'status' => 'posted',
                    'journal_type' => 'system',
                    'source_type' => PosOrder::class,
                    'source_id' => $order->id,
                    'branch_id' => $branchId,
                    'lines' => [
                        [
                            'account_id' => $cogsAccount->id,
                            'branch_id' => $branchId,
                            'debit' => (string) $order->cogs_total,
                            'credit' => '0.00',
                            'memo' => $memo,
                        ],
                        [
                            'account_id' => $inventoryAccount->id,
                            'branch_id' => (int) ($order->warehouse->branch_id ?? $branchId),
                            'debit' => '0.00',
                            'credit' => (string) $order->cogs_total,
                            'memo' => $memo,
                        ],
                    ],
                ]);

                $order->forceFill(['cogs_journal_entry_id' => $cogsJournal->id])->save();
            }

            return $salesJournal;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function salesLines(PosOrder $order, string $entryDate, int $branchId): array
    {
        $payments = $this->settledPayments($order);
        $memo = "POS {$order->order_number}";
        $lines = [];

        $cashNet = $this->cashNet($order, $payments);

        if (bccomp($cashNet, '0.00', 2) > 0) {
            $cashAccount = $this->resolveTerminalCashAccount($order->posTerminal, $entryDate);
            $lines[] = $this->line($cashAccount->id, $branchId, $cashNet, '0.00', $memo);
        }

        foreach ($this->groupByTargetAccount($payments->where('payment_method', '!=', PosPayment::METHOD_CASH), $entryDate) as $accountId => $amount) {
            $lines[] = $this->line($accountId, $branchId, $amount, '0.00', $memo);
        }

        if (bccomp((string) $order->discount_amount, '0.00', 2) > 0) {
            $discountAccount = $this->resolveControlAccount->execute(self::DISCOUNT_ACCOUNT_CODE, $entryDate);
            $lines[] = $this->line($discountAccount->id, $branchId, (string) $order->discount_amount, '0.00', $memo);
        }

        $rounding = (string) $order->rounding_amount;

        if (bccomp($rounding, '0.00', 2) < 0) {
            $shortage = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'pos_cash_shortage_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
            $lines[] = $this->line($shortage->id, $branchId, bcmul($rounding, '-1', 2), '0.00', $memo);
        } elseif (bccomp($rounding, '0.00', 2) > 0) {
            $overage = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'pos_cash_overage_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
            $lines[] = $this->line($overage->id, $branchId, '0.00', $rounding, $memo);
        }

        $embeddedTax = $this->embeddedTaxTotal($order);
        $revenue = bcsub((string) $order->subtotal, $embeddedTax, 2);

        if (bccomp($revenue, '0.00', 2) !== 0) {
            $revenueAccount = $this->resolveControlAccount->execute(self::REVENUE_ACCOUNT_CODE, $entryDate);
            $lines[] = $this->line($revenueAccount->id, $branchId, '0.00', $revenue, $memo);
        }

        if (bccomp((string) $order->tax_amount, '0.00', 2) > 0) {
            $vatAccount = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'tax_ppn_output_default_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
            $lines[] = $this->line($vatAccount->id, $branchId, '0.00', (string) $order->tax_amount, $memo);
        }

        $feePayments = $payments->filter(fn (PosPayment $payment): bool => bccomp((string) $payment->mdr_fee_amount, '0.00', 2) > 0);

        if ($feePayments->isNotEmpty()) {
            $feeAccount = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'payment_gateway_fee_expense_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
            $feeTotal = '0.00';

            foreach ($feePayments as $payment) {
                $feeTotal = bcadd($feeTotal, (string) $payment->mdr_fee_amount, 2);
            }

            $lines[] = $this->line($feeAccount->id, $branchId, $feeTotal, '0.00', $memo);

            foreach ($this->groupByTargetAccount($feePayments, $entryDate, 'mdr_fee_amount') as $accountId => $amount) {
                $lines[] = $this->line($accountId, $branchId, '0.00', $amount, $memo);
            }
        }

        return $lines;
    }

    /**
     * @return Collection<int, PosPayment>
     */
    private function settledPayments(PosOrder $order): Collection
    {
        return $order->payments
            ->filter(fn (PosPayment $payment): bool => $payment->payment_intent_id === null
                || in_array($payment->paymentIntent?->status, self::SETTLED_INTENT_STATUSES, true))
            ->values();
    }

    /**
     * @param  Collection<int, PosPayment>  $payments
     */
    private function cashNet(PosOrder $order, Collection $payments): string
    {
        $cash = '0.00';

        foreach ($payments->where('payment_method', PosPayment::METHOD_CASH) as $payment) {
            $cash = bcadd($cash, (string) $payment->amount, 2);
        }

        $net = bcsub($cash, (string) $order->change_amount, 2);

        if (bccomp($net, '0.00', 2) < 0) {
            throw new LogicException("POS order {$order->order_number} has change_amount greater than cash received.");
        }

        return $net;
    }

    /**
     * @param  Collection<int, PosPayment>  $payments
     * @return array<int, string> account id => nominal
     */
    private function groupByTargetAccount(Collection $payments, string $entryDate, string $column = 'amount'): array
    {
        $grouped = [];

        foreach ($payments as $payment) {
            $resolved = $this->resolveControlAccount->resolveLeafCounterpart($payment->targetAccount, $entryDate);

            if ($resolved === null) {
                throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                    'setting' => 'pos_payments.target_account_id',
                ]);
            }

            $grouped[$resolved->id] = bcadd($grouped[$resolved->id] ?? '0.00', (string) $payment->{$column}, 2);
        }

        return $grouped;
    }

    private function resolveTerminalCashAccount(?PosTerminal $terminal, string $entryDate): Account
    {
        $account = $terminal?->cashDrawerAccount;

        $resolved = $account !== null
            ? $this->resolveControlAccount->resolveLeafCounterpart($account, $entryDate)
            : null;

        if ($resolved === null) {
            throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                'setting' => 'pos_terminals.cash_drawer_account_id',
            ]);
        }

        return $resolved;
    }

    /**
     * PPN yang sudah melekat pada harga inklusif tidak boleh diakui dua kali di pendapatan.
     */
    private function embeddedTaxTotal(PosOrder $order): string
    {
        $total = '0.00';

        foreach ($order->items as $item) {
            if ($item->taxRule?->is_inclusive === true) {
                $total = bcadd($total, (string) $item->tax_amount, 2);
            }
        }

        return $total;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertBalanced(array $lines): void
    {
        $debit = '0.00';
        $credit = '0.00';

        foreach ($lines as $line) {
            $debit = bcadd($debit, (string) $line['debit'], 2);
            $credit = bcadd($credit, (string) $line['credit'], 2);
        }

        if (bccomp($debit, $credit, 2) !== 0) {
            throw new LogicException("POS journal is not balanced: debit {$debit} != credit {$credit}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function line(int $accountId, int $branchId, string $debit, string $credit, string $memo): array
    {
        return [
            'account_id' => $accountId,
            'branch_id' => $branchId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => $memo,
        ];
    }
}
