<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refund tunai / retur produk pesanan POS native ber-SoD (T6C-POS-PR9, #1260).
 *
 * Idempoten penuh atas `(company_id, client_idempotency_key)`. Nilai refund dihitung proporsional
 * presisi BCMath dari snapshot baris pesanan asal (`dpp_multiplier_snapshot` tidak dihitung ulang);
 * refund penuh terakhir menyerap sisa pembulatan agar total kumulatif tidak melampaui pesanan.
 * Jurnal membalik pendapatan + PPN terhadap laci kas / kliring pembayaran asal; mode
 * `product_return` juga memulihkan stok lot/serial (`pos_return`) dan membalik HPP.
 */
class RefundPosOrderAction
{
    public const REVENUE_ACCOUNT_CODE = '41000';

    public const COGS_ACCOUNT_CODE = '51000';

    public const INVENTORY_ACCOUNT_CODE = '11300';

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly StockPostingService $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, PosOrder $order, array $data, User $actor, User $supervisor): PosRefund
    {
        return DB::transaction(function () use ($terminal, $order, $data, $actor, $supervisor): PosRefund {
            $existing = PosRefund::query()
                ->where('company_id', $terminal->company_id)
                ->where('client_idempotency_key', (string) $data['client_idempotency_key'])
                ->first();

            if ($existing !== null) {
                if ((int) $existing->pos_order_id !== (int) $order->id) {
                    throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
                }

                return $existing->load('items');
            }

            $locked = PosOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertTerminalScope($terminal, $locked);
            $this->assertSupervisor($actor, $supervisor);

            if ($locked->status === PosOrder::STATUS_REFUNDED) {
                throw ApiErrorException::translated(409, 'pos.order_already_refunded', 'pos.order_already_refunded');
            }

            if ($locked->status !== PosOrder::STATUS_COMPLETED) {
                throw ApiErrorException::translated(409, 'pos.order_not_refundable', 'pos.order_not_refundable');
            }

            $mode = (string) $data['refund_mode'];

            if (! in_array($mode, [PosRefund::MODE_CASH, PosRefund::MODE_PRODUCT_RETURN], true)) {
                throw ApiErrorException::translated(422, 'pos.refund_mode_invalid', 'pos.refund_mode_invalid');
            }

            $refundedAt = isset($data['refunded_at']) && $data['refunded_at'] !== ''
                ? Carbon::createFromFormat('Y-m-d H:i:s', (string) $data['refunded_at'])
                : now();

            $postingDate = $this->resolvePostingDate->execute($refundedAt, (int) $terminal->company_id);

            if ($postingDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            $shift = PosShift::query()
                ->where('pos_terminal_id', $terminal->id)
                ->where('status', PosShift::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if ($shift === null) {
                throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
            }

            $locked->loadMissing('items');
            $lines = $this->buildLines($locked, $mode, array_values($data['items']));

            $previousTotal = $this->previousRefundTotal($locked);

            if (bccomp(bcadd($previousTotal, $lines['grand_total'], 2), (string) $locked->grand_total, 2) > 0) {
                throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
            }

            $refund = PosRefund::query()->create([
                'company_id' => $terminal->company_id,
                'branch_id' => $terminal->branch_id,
                'warehouse_id' => $terminal->warehouse_id,
                'pos_order_id' => $locked->id,
                'pos_shift_id' => $shift->id,
                'refund_number' => $this->numbers->execute(
                    'pos_refund',
                    'RFD',
                    (int) $terminal->branch_id,
                    $refundedAt,
                    (int) $terminal->company_id,
                ),
                'client_idempotency_key' => (string) $data['client_idempotency_key'],
                'refund_mode' => $mode,
                'refunded_at' => $refundedAt,
                'effective_posting_date' => $postingDate,
                'tax_period_year' => (int) $refundedAt->year,
                'tax_period_month' => (int) $refundedAt->month,
                'dpp_amount' => $lines['dpp_amount'],
                'tax_amount' => $lines['tax_amount'],
                'grand_total' => $lines['grand_total'],
                'created_by' => $actor->id,
                'approved_by_user_id' => $supervisor->id,
                'reason' => trim((string) $data['reason']),
                'notes' => $data['notes'] ?? null,
            ]);

            $refund->items()->createMany($lines['items']);

            if ($mode === PosRefund::MODE_PRODUCT_RETURN) {
                $this->stock->postPosRefundReturn($refund->refresh());
            }

            $this->postJournal($refund, $locked, $terminal, $postingDate, $lines, $mode);

            $this->reduceExpectedCash($shift, $locked, $terminal, $postingDate, $lines['grand_total']);

            if ($this->isFullyRefunded($locked)) {
                $locked->forceFill(['status' => PosOrder::STATUS_REFUNDED])->save();
            }

            return $refund->refresh()->load('items');
        });
    }

    private function assertTerminalScope(PosTerminal $terminal, PosOrder $order): void
    {
        if ((int) $order->company_id !== (int) $terminal->company_id
            || (int) $order->branch_id !== (int) $terminal->branch_id) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }
    }

    private function assertSupervisor(User $actor, User $supervisor): void
    {
        if ((int) $supervisor->id === (int) $actor->id) {
            throw ApiErrorException::translated(
                403,
                'pos.void_refund_self_approval_forbidden',
                'pos.void_refund_self_approval_forbidden',
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{dpp_amount: string, tax_amount: string, grand_total: string, cogs_amount: string, items: list<array<string, mixed>>}
     */
    private function buildLines(PosOrder $order, string $mode, array $rows): array
    {
        /** @var Collection<int, PosOrderItem> $orderItems */
        $orderItems = $order->items->keyBy('id');
        $returned = $this->previousRefundItems($order);

        $items = [];
        $localQuantity = [];
        $dppTotal = '0.00';
        $taxTotal = '0.00';
        $grandTotal = '0.00';
        $cogsTotal = '0.00';

        foreach ($rows as $index => $row) {
            $orderItemId = (int) ($row['pos_order_item_id'] ?? 0);
            /** @var PosOrderItem|null $orderItem */
            $orderItem = $orderItems->get($orderItemId);

            if ($orderItem === null) {
                throw ApiErrorException::translated(422, 'pos.refund_item_not_found', 'pos.refund_item_not_found');
            }

            $quantity = $this->decimal($row['quantity'] ?? null, "items.{$index}.quantity");

            if (bccomp($quantity, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => __('pos.quantity_must_be_positive'),
                ]);
            }

            $limit = $mode === PosRefund::MODE_PRODUCT_RETURN
                ? BcMath::round((string) $orderItem->allocated_quantity, 2)
                : BcMath::round((string) $orderItem->quantity, 2);

            $localQuantity[$orderItemId] = bcadd($localQuantity[$orderItemId] ?? '0.00', $quantity, 2);
            $cumulative = bcadd($returned['quantity'][$orderItemId] ?? '0.00', $localQuantity[$orderItemId], 2);

            if (bccomp($cumulative, $limit, 2) > 0) {
                throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
            }

            $itemQuantity = BcMath::round((string) $orderItem->quantity, 2);
            $returnedQuantity = BcMath::round((string) ($returned['quantity'][$orderItemId] ?? '0.00'), 2);
            $remainingQuantity = bcsub($itemQuantity, $returnedQuantity, 2);
            $isFinalSlice = bccomp($quantity, $remainingQuantity, 2) === 0;

            $dpp = $isFinalSlice
                ? bcsub(BcMath::round((string) $orderItem->dpp_amount, 2), $returned['dpp'][$orderItemId] ?? '0.00', 2)
                : BcMath::round(bcdiv(bcmul(BcMath::round((string) $orderItem->dpp_amount, 2), $quantity, 8), $itemQuantity, 8), 2);
            $tax = $isFinalSlice
                ? bcsub(BcMath::round((string) $orderItem->tax_amount, 2), $returned['tax'][$orderItemId] ?? '0.00', 2)
                : BcMath::round(bcdiv(bcmul(BcMath::round((string) $orderItem->tax_amount, 2), $quantity, 8), $itemQuantity, 8), 2);

            $dpp = bccomp($dpp, '0.00', 2) < 0 ? '0.00' : $dpp;
            $tax = bccomp($tax, '0.00', 2) < 0 ? '0.00' : $tax;
            $lineTotal = bcadd($dpp, $tax, 2);

            $items[] = [
                'pos_order_item_id' => $orderItemId,
                'product_id' => (int) $orderItem->product_id,
                'quantity' => $quantity,
                'dpp_amount' => $dpp,
                'tax_amount' => $tax,
                'line_total' => $lineTotal,
                'returned_lot_allocations' => is_array($row['returned_lot_allocations'] ?? null)
                    ? $row['returned_lot_allocations']
                    : null,
            ];

            $dppTotal = bcadd($dppTotal, $dpp, 2);
            $taxTotal = bcadd($taxTotal, $tax, 2);
            $grandTotal = bcadd($grandTotal, $lineTotal, 2);
            $cogsTotal = bcadd($cogsTotal, bcmul($quantity, (string) $orderItem->unit_cost_snapshot, 2), 2);
        }

        if ($items === [] || bccomp($grandTotal, '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
        }

        return [
            'dpp_amount' => $dppTotal,
            'tax_amount' => $taxTotal,
            'grand_total' => $grandTotal,
            'cogs_amount' => $cogsTotal,
            'items' => $items,
        ];
    }

    /**
     * @return array{quantity: array<int, string>, dpp: array<int, string>, tax: array<int, string>}
     */
    private function previousRefundItems(PosOrder $order): array
    {
        $refundIds = PosRefund::query()->where('pos_order_id', $order->id)->pluck('id');
        $result = ['quantity' => [], 'dpp' => [], 'tax' => []];

        if ($refundIds->isEmpty()) {
            return $result;
        }

        foreach (PosRefundItem::query()->whereIn('pos_refund_id', $refundIds)->get() as $item) {
            $id = (int) $item->pos_order_item_id;
            $result['quantity'][$id] = bcadd($result['quantity'][$id] ?? '0.00', (string) $item->quantity, 2);
            $result['dpp'][$id] = bcadd($result['dpp'][$id] ?? '0.00', (string) $item->dpp_amount, 2);
            $result['tax'][$id] = bcadd($result['tax'][$id] ?? '0.00', (string) $item->tax_amount, 2);
        }

        return $result;
    }

    private function previousRefundTotal(PosOrder $order): string
    {
        $total = '0.00';

        foreach (PosRefund::query()->where('pos_order_id', $order->id)->pluck('grand_total') as $amount) {
            $total = bcadd($total, (string) $amount, 2);
        }

        return $total;
    }

    /**
     * @param  array{dpp_amount: string, tax_amount: string, grand_total: string, cogs_amount: string, items: list<array<string, mixed>>}  $lines
     */
    private function postJournal(
        PosRefund $refund,
        PosOrder $order,
        PosTerminal $terminal,
        string $postingDate,
        array $lines,
        string $mode,
    ): void {
        $branchId = (int) $refund->branch_id;
        $memo = "POS Refund {$refund->refund_number}";
        $journalLines = [];

        $revenue = $this->resolveControlAccount->execute(self::REVENUE_ACCOUNT_CODE, $postingDate);
        $journalLines[] = $this->line($revenue->id, $branchId, $lines['dpp_amount'], '0.00', $memo);

        if (bccomp($lines['tax_amount'], '0.00', 2) > 0) {
            $vat = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'tax_ppn_output_default_account_id',
                $postingDate,
                'accounting.gl_setting_not_configured',
            );
            $journalLines[] = $this->line($vat->id, $branchId, $lines['tax_amount'], '0.00', $memo);
        }

        [$creditAccount] = $this->refundCreditAccount($terminal, $order, $postingDate);
        $journalLines[] = $this->line($creditAccount->id, $branchId, '0.00', $lines['grand_total'], $memo);

        if ($mode === PosRefund::MODE_PRODUCT_RETURN) {
            $cogs = $lines['cogs_amount'];

            if (bccomp($cogs, '0.00', 2) > 0) {
                $inventory = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $postingDate);
                $cogsAccount = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $postingDate);
                $journalLines[] = $this->line($inventory->id, $branchId, $cogs, '0.00', $memo);
                $journalLines[] = $this->line($cogsAccount->id, $branchId, '0.00', $cogs, $memo);
            }
        }

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $postingDate,
            'reference' => $refund->refund_number,
            'description' => "POS Refund {$order->order_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PosRefund::class,
            'source_id' => $refund->id,
            'branch_id' => $branchId,
            'lines' => $journalLines,
        ]);

        $refund->forceFill(['journal_entry_id' => $journal->id])->save();
    }

    /**
     * Refund tunai hanya bila seluruh pembayaran asal tunai; selain itu kembali ke kliring pembayaran.
     *
     * @return array{0: Account, 1: bool}
     */
    private function refundCreditAccount(PosTerminal $terminal, PosOrder $order, string $postingDate): array
    {
        $payments = $order->payments()->get();
        $allCash = $payments->isNotEmpty()
            && $payments->every(fn (PosPayment $payment): bool => $payment->payment_method === PosPayment::METHOD_CASH);

        if ($allCash) {
            $cash = $this->resolveControlAccount->resolveLeafCounterpart($terminal->cashDrawerAccount, $postingDate);

            if ($cash === null) {
                throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                    'setting' => 'pos_terminals.cash_drawer_account_id',
                ]);
            }

            return [$cash, true];
        }

        // Pembayaran campuran: kembalikan ke kliring pembayaran non-tunai (bukan laci kas), agar kas
        // diharapkan shift tidak turun untuk porsi yang bukan tunai.
        $payment = $payments->first(
            fn (PosPayment $candidate): bool => $candidate->payment_method !== PosPayment::METHOD_CASH,
        );
        $clearing = $payment instanceof PosPayment
            ? $this->resolveControlAccount->resolveLeafCounterpart($payment->targetAccount, $postingDate)
            : null;

        if ($clearing === null) {
            $clearing = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'payment_gateway_clearing_account_id',
                $postingDate,
                'accounting.gl_setting_not_configured',
            );
        }

        return [$clearing, false];
    }

    private function reduceExpectedCash(
        PosShift $shift,
        PosOrder $order,
        PosTerminal $terminal,
        string $postingDate,
        string $amount,
    ): void {
        [, $cash] = $this->refundCreditAccount($terminal, $order, $postingDate);

        if (! $cash) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcsub((string) $shift->expected_cash_amount, $amount, 2),
        ])->save();
    }

    private function isFullyRefunded(PosOrder $order): bool
    {
        $refundIds = PosRefund::query()->where('pos_order_id', $order->id)->pluck('id');
        $returned = PosRefundItem::query()
            ->whereIn('pos_refund_id', $refundIds)
            ->selectRaw('pos_order_item_id, SUM(quantity) as returned_quantity')
            ->groupBy('pos_order_item_id')
            ->pluck('returned_quantity', 'pos_order_item_id');

        $allQuantitiesReturned = true;

        foreach ($order->items as $item) {
            if (bccomp((string) ($returned[$item->id] ?? '0.00'), (string) $item->quantity, 2) < 0) {
                $allQuantitiesReturned = false;

                break;
            }
        }

        if ($allQuantitiesReturned) {
            return true;
        }

        // Refund saat ini sudah tersimpan, jadi previousRefundTotal() sudah memuatnya.
        return bccomp($this->previousRefundTotal($order), (string) $order->grand_total, 2) >= 0;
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

    /**
     * Nilai desimal tanpa float: notasi ilmiah dan nilai negatif ditolak (422 validasi).
     */
    private function decimal(mixed $value, string $attribute): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', 2);
        }

        if (is_string($value) && preg_match('/\A\d{1,13}(\.\d{1,4})?\z/', trim($value)) === 1) {
            return BcMath::round(trim($value), 2);
        }

        throw ValidationException::withMessages([
            $attribute => __('pos.invalid_decimal_amount', ['attribute' => $attribute]),
        ]);
    }
}
