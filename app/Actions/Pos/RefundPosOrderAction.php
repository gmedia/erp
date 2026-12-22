<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Models\JournalEntry;
use App\Models\PaymentIntent;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\StockMovement;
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
 * Idempoten penuh atas `(company_id, client_idempotency_key)`. Nilai refund diiris independen dari
 * snapshot baris pesanan asal (`line_total`, `dpp_amount`, `tax_amount`) sehingga rumus PMK 131/2024
 * (`dpp = 11/12 x harga`) tidak kehilangan porsi DPP saat PPN eksklusif; diskon nota dan pembulatan
 * kas dibalik proporsional dan irisan terakhir menyerap sisa agar refund penuh tepat 100%.
 * Sisi kredit jurnal dialokasikan ke kliring pembayaran non-tunai asal lebih dulu, baru laci kas;
 * `expected_cash_amount` shift hanya turun sebesar porsi tunai. Mode `product_return` memulihkan stok
 * hanya sebatas kuantitas fisik yang benar-benar keluar; kelebihan retur diserap ke `PosStockVariance`
 * `pending_review` (tanpa stok hantu) melalui kliring `21160`.
 */
class RefundPosOrderAction
{
    public const REVENUE_ACCOUNT_CODE = '41000';

    public const COGS_ACCOUNT_CODE = '51000';

    public const INVENTORY_ACCOUNT_CODE = '11300';

    public const DISCOUNT_ACCOUNT_CODE = '41900';

    private const SECURITY_EVENT_SELF_APPROVAL = 'pos_void_refund_self_approval_forbidden';

    /** @var list<string> */
    private const SETTLED_INTENT_STATUSES = [
        PaymentIntent::STATUS_SUCCEEDED,
        PaymentIntent::STATUS_PARTIALLY_PAID,
        PaymentIntent::STATUS_OVERPAID_SETTLED,
    ];

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly StockPostingService $stock,
        private readonly RecordSecurityLogAction $securityLogs,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, PosOrder $order, array $data, User $actor, User $supervisor): PosRefund
    {
        return DB::transaction(function () use ($terminal, $order, $data, $actor, $supervisor): PosRefund {
            // Kunci pesanan lebih dulu: retry idempotensi dan void/refund bersamaan antre di baris ini,
            // bukan balapan pada unique index `pos_refunds` (500 QueryException).
            $locked = PosOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertTerminalScope($terminal, $locked);
            $this->assertSupervisor($terminal, $locked, $actor, $supervisor);

            $existing = PosRefund::query()
                ->where('company_id', $terminal->company_id)
                ->where('client_idempotency_key', (string) $data['client_idempotency_key'])
                ->first();

            if ($existing !== null) {
                if ((int) $existing->pos_order_id !== (int) $locked->id) {
                    throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
                }

                return $existing->load('items');
            }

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

            // Urutan lock konsisten: PosOrder -> PosShift -> PosStockVariance (id ascending).
            $shift = PosShift::query()
                ->where('pos_terminal_id', $terminal->id)
                ->where('status', PosShift::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if ($shift === null) {
                throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
            }

            $locked->loadMissing('items.product');
            $pendingVariances = $mode === PosRefund::MODE_PRODUCT_RETURN
                ? $locked->stockVariances()
                    ->where('status', PosStockVariance::STATUS_PENDING_REVIEW)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : new Collection;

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

            $createdItems = $refund->items()->orderBy('id')->get();
            $physicalQuantities = $this->indexQuantities($createdItems, $lines['physical_quantities']);
            $shortageQuantities = $this->indexQuantities($createdItems, $lines['shortage_quantities']);

            $cogsShortage = '0.00';
            $absorbedVariances = new Collection;

            if ($mode === PosRefund::MODE_PRODUCT_RETURN) {
                $this->stock->postPosRefundReturn($refund->refresh(), $physicalQuantities);

                [$cogsShortage, $absorbedVariances] = $this->absorbShortageIntoVariances(
                    $refund,
                    $pendingVariances,
                    $shortageQuantities,
                    (int) $supervisor->id,
                );
            }

            $credit = $this->creditAllocations($terminal, $locked, $postingDate, $lines['grand_total'], $previousTotal);

            $journal = $this->postJournal($refund, $locked, $postingDate, $lines, $mode, $cogsShortage, $credit['lines']);

            foreach ($absorbedVariances as $variance) {
                if ($variance->status === PosStockVariance::STATUS_VOIDED) {
                    $variance->forceFill(['resolution_journal_entry_id' => $journal->id])->save();
                }
            }

            $this->reduceExpectedCash($shift, $credit['cash']);

            if ($this->isFullyRefunded($locked)) {
                $locked->forceFill(['status' => PosOrder::STATUS_REFUNDED])->save();
            }

            return $refund->refresh()->load('items');
        });
    }

    /**
     * @param  Collection<int, PosRefundItem>  $items
     * @param  list<string>  $quantities
     * @return array<int, string> pos_refund_item_id => quantity
     */
    private function indexQuantities(Collection $items, array $quantities): array
    {
        $indexed = [];

        foreach ($items->values() as $index => $item) {
            $indexed[(int) $item->id] = $quantities[$index] ?? '0.00';
        }

        return $indexed;
    }

    private function assertTerminalScope(PosTerminal $terminal, PosOrder $order): void
    {
        if ((int) $order->company_id !== (int) $terminal->company_id
            || (int) $order->branch_id !== (int) $terminal->branch_id) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }
    }

    /**
     * SoD: penyetuju tidak boleh pembuat maupun kasir pemilik pesanan. Kasus kedua menutup celah
     * pergantian shift pada tablet bersama (supervisor = kasir shift sebelumnya).
     */
    private function assertSupervisor(PosTerminal $terminal, PosOrder $order, User $actor, User $supervisor): void
    {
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
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *     dpp_amount: string,
     *     tax_amount: string,
     *     revenue_amount: string,
     *     grand_total: string,
     *     cogs_physical: string,
     *     discount_slice: string,
     *     rounding_slice: string,
     *     physical_quantities: list<string>,
     *     shortage_quantities: list<string>,
     *     items: list<array<string, mixed>>
     * }
     */
    private function buildLines(PosOrder $order, string $mode, array $rows): array
    {
        /** @var Collection<int, PosOrderItem> $orderItems */
        $orderItems = $order->items->keyBy('id');
        $returned = $this->previousRefundItems($order);
        $previousPhysical = $this->previousPhysicalReturns($order);
        $reconciled = $this->reconciledVarianceQuantities($order);

        $items = [];
        $localQuantity = [];
        $dppTotal = '0.00';
        $taxTotal = '0.00';
        $lineTotalTotal = '0.00';
        $cogsPhysicalTotal = '0.00';
        $physicalQuantities = [];
        $shortageQuantities = [];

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

            $itemQuantity = BcMath::round((string) $orderItem->quantity, 2);
            $localQuantity[$orderItemId] = bcadd($localQuantity[$orderItemId] ?? '0.00', $quantity, 2);
            $cumulative = bcadd($returned['quantity'][$orderItemId] ?? '0.00', $localQuantity[$orderItemId], 2);

            // Retur produk boleh sampai sisa kuantitas pesanan; porsi di atas stok teralokasi diserap
            // ke varians, bukan menciptakan stok hantu.
            if (bccomp($cumulative, $itemQuantity, 2) > 0) {
                throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
            }

            $isFinalSlice = bccomp($cumulative, $itemQuantity, 2) === 0;

            $lineTotal = $this->sliceAmount((string) $orderItem->line_total, $returned['line_total'][$orderItemId] ?? '0.00', $quantity, $itemQuantity, $isFinalSlice);
            $dpp = $this->sliceAmount((string) $orderItem->dpp_amount, $returned['dpp'][$orderItemId] ?? '0.00', $quantity, $itemQuantity, $isFinalSlice);
            $tax = $this->sliceAmount((string) $orderItem->tax_amount, $returned['tax'][$orderItemId] ?? '0.00', $quantity, $itemQuantity, $isFinalSlice);

            $physical = '0.00';
            $shortage = '0.00';

            if ($mode === PosRefund::MODE_PRODUCT_RETURN) {
                $physical = $this->physicalReturnQuantity($orderItem, $quantity, $previousPhysical, $reconciled);
                $shortage = bcsub($quantity, $physical, 2);
                $cogsPhysicalTotal = bcadd($cogsPhysicalTotal, bcmul($physical, (string) $orderItem->unit_cost_snapshot, 2), 2);
            }

            $allocations = null;

            if ($mode === PosRefund::MODE_PRODUCT_RETURN && $orderItem->product->requiresTracking()) {
                $allocations = $this->validatedLotAllocations($row['returned_lot_allocations'] ?? null, $physical, $index);
            }

            $items[] = [
                'pos_order_item_id' => $orderItemId,
                'product_id' => (int) $orderItem->product_id,
                'quantity' => $quantity,
                'dpp_amount' => $dpp,
                'tax_amount' => $tax,
                'line_total' => $lineTotal,
                'returned_lot_allocations' => $allocations,
            ];

            $dppTotal = bcadd($dppTotal, $dpp, 2);
            $taxTotal = bcadd($taxTotal, $tax, 2);
            $lineTotalTotal = bcadd($lineTotalTotal, $lineTotal, 2);
            $physicalQuantities[] = $physical;
            $shortageQuantities[] = $shortage;
        }

        if ($items === [] || bccomp($lineTotalTotal, '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
        }

        $orderLineTotal = '0.00';

        foreach ($orderItems as $orderItem) {
            $orderLineTotal = bcadd($orderLineTotal, BcMath::round((string) $orderItem->line_total, 2), 2);
        }

        $previousLineTotal = '0.00';

        foreach ($returned['line_total'] as $amount) {
            $previousLineTotal = bcadd($previousLineTotal, (string) $amount, 2);
        }

        $cumulativeLineTotal = bcadd($previousLineTotal, $lineTotalTotal, 2);
        $discountSlice = $this->cumulativeShare((string) $order->discount_amount, $previousLineTotal, $cumulativeLineTotal, $orderLineTotal);
        $roundingSlice = $this->cumulativeShare((string) $order->rounding_amount, $previousLineTotal, $cumulativeLineTotal, $orderLineTotal);

        $revenueAmount = bcadd(bcsub($lineTotalTotal, $taxTotal, 2), $discountSlice, 2);
        $grandTotal = bcadd($lineTotalTotal, $roundingSlice, 2);

        return [
            'dpp_amount' => $dppTotal,
            'tax_amount' => $taxTotal,
            'revenue_amount' => $revenueAmount,
            'grand_total' => $grandTotal,
            'cogs_physical' => $cogsPhysicalTotal,
            'discount_slice' => $discountSlice,
            'rounding_slice' => $roundingSlice,
            'physical_quantities' => $physicalQuantities,
            'shortage_quantities' => $shortageQuantities,
            'items' => $items,
        ];
    }

    /**
     * Irisan nominal snapshot: porsi proporsional, irisan terakhir menyerap sisa pembulatan.
     */
    private function sliceAmount(string $snapshot, string $previouslyRefunded, string $quantity, string $itemQuantity, bool $isFinalSlice): string
    {
        $snapshotAmount = BcMath::round($snapshot, 2);
        $remaining = bcsub($snapshotAmount, BcMath::round($previouslyRefunded, 2), 2);

        if ($isFinalSlice) {
            $slice = $remaining;
        } elseif (bccomp($itemQuantity, '0.00', 2) === 0) {
            $slice = '0.00';
        } else {
            $slice = BcMath::round(bcdiv(bcmul($snapshotAmount, $quantity, 8), $itemQuantity, 8), 2);
        }

        return bccomp($slice, '0.00', 2) < 0 ? '0.00' : $slice;
    }

    /**
     * Porsi kumulatif diskon/pembulatan proporsional terhadap line_total; selisih kumulatif
     * membuat irisan terakhir selalu menutup tepat 100% saat seluruh baris direfund.
     */
    private function cumulativeShare(string $total, string $previousLineTotal, string $cumulativeLineTotal, string $orderLineTotal): string
    {
        if (bccomp($total, '0.00', 2) === 0 || bccomp($orderLineTotal, '0.00', 2) === 0) {
            return '0.00';
        }

        $previousShare = bccomp($previousLineTotal, '0.00', 2) > 0
            ? BcMath::round(bcdiv(bcmul($total, $previousLineTotal, 8), $orderLineTotal, 8), 2)
            : '0.00';
        $cumulativeShare = BcMath::round(bcdiv(bcmul($total, $cumulativeLineTotal, 8), $orderLineTotal, 8), 2);

        return bcsub($cumulativeShare, $previousShare, 2);
    }

    /**
     * Kuantitas fisik yang benar-benar keluar gudang: sisa `allocated_quantity` (dikurangi retur
     * fisik sebelumnya) ditambah varians yang sudah direkonsiliasi lewat replenishment.
     *
     * @param  array<int, string>  $previousPhysical
     * @param  array<int, string>  $reconciled
     */
    private function physicalReturnQuantity(PosOrderItem $orderItem, string $quantity, array $previousPhysical, array $reconciled): string
    {
        $itemId = (int) $orderItem->id;
        $allocated = BcMath::round((string) $orderItem->allocated_quantity, 2);
        $returnedPhysical = BcMath::round($previousPhysical[$itemId] ?? '0.00', 2);
        $remainingAllocated = bcsub($allocated, $returnedPhysical, 2);
        $remainingAllocated = bccomp($remainingAllocated, '0.00', 2) < 0 ? '0.00' : $remainingAllocated;

        $overflow = bcsub($returnedPhysical, $allocated, 2);
        $overflow = bccomp($overflow, '0.00', 2) < 0 ? '0.00' : $overflow;
        $reconciledRemaining = bcsub(BcMath::round($reconciled[$itemId] ?? '0.00', 2), $overflow, 2);
        $reconciledRemaining = bccomp($reconciledRemaining, '0.00', 2) < 0 ? '0.00' : $reconciledRemaining;

        $cover = bcadd($remainingAllocated, $reconciledRemaining, 2);

        return bccomp($quantity, $cover, 2) <= 0 ? $quantity : $cover;
    }

    /**
     * Validasi struktural alokasi lot/serial yang dikirim kasir. Validasi otoritatif terhadap
     * StockMovementLot penjualan asli dilakukan StockPostingService sebelum movement dibuat.
     *
     * @return list<array<string, mixed>>|null
     */
    private function validatedLotAllocations(mixed $allocations, string $physicalQuantity, int $index): ?array
    {
        if ($allocations === null) {
            return null;
        }

        if (! is_array($allocations)) {
            throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
        }

        $total = '0.00';
        $normalized = [];

        foreach (array_values($allocations) as $rowIndex => $allocation) {
            if (! is_array($allocation)) {
                throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
            }

            $quantity = $this->decimal($allocation['quantity'] ?? null, "items.{$index}.returned_lot_allocations.{$rowIndex}.quantity");
            $lotNumber = isset($allocation['lot_number']) && is_string($allocation['lot_number']) ? trim($allocation['lot_number']) : null;
            $serialNumber = isset($allocation['serial_number']) && is_string($allocation['serial_number']) ? trim($allocation['serial_number']) : null;

            if (bccomp($quantity, '0.00', 2) <= 0 || ($lotNumber === null || $lotNumber === '') && ($serialNumber === null || $serialNumber === '')) {
                throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
            }

            $normalized[] = [
                'lot_number' => $lotNumber !== '' ? $lotNumber : null,
                'serial_number' => $serialNumber !== '' ? $serialNumber : null,
                'quantity' => $quantity,
            ];
            $total = bcadd($total, $quantity, 2);
        }

        if (bccomp($total, $physicalQuantity, 2) !== 0) {
            throw ApiErrorException::translated(422, 'wms.lot_allocation_required', 'wms_api.lot_allocation_required');
        }

        return $normalized;
    }

    /**
     * @return array{quantity: array<int, string>, dpp: array<int, string>, tax: array<int, string>, line_total: array<int, string>}
     */
    private function previousRefundItems(PosOrder $order): array
    {
        $refundIds = PosRefund::query()->where('pos_order_id', $order->id)->pluck('id');
        $result = ['quantity' => [], 'dpp' => [], 'tax' => [], 'line_total' => []];

        if ($refundIds->isEmpty()) {
            return $result;
        }

        foreach (PosRefundItem::query()->whereIn('pos_refund_id', $refundIds)->get() as $item) {
            $id = (int) $item->pos_order_item_id;
            $result['quantity'][$id] = bcadd($result['quantity'][$id] ?? '0.00', (string) $item->quantity, 2);
            $result['dpp'][$id] = bcadd($result['dpp'][$id] ?? '0.00', (string) $item->dpp_amount, 2);
            $result['tax'][$id] = bcadd($result['tax'][$id] ?? '0.00', (string) $item->tax_amount, 2);
            $result['line_total'][$id] = bcadd($result['line_total'][$id] ?? '0.00', (string) $item->line_total, 2);
        }

        return $result;
    }

    /**
     * Kuantitas yang sudah dipulihkan movement `pos_return` sebelumnya (void/refund).
     *
     * @return array<int, string>
     */
    private function previousPhysicalReturns(PosOrder $order): array
    {
        $refundIds = PosRefund::query()->where('pos_order_id', $order->id)->pluck('id');

        return StockMovement::query()
            ->where('movement_type', 'pos_return')
            ->where('warehouse_id', $order->warehouse_id)
            ->where(function ($query) use ($order, $refundIds): void {
                $query->where(function ($inner) use ($order): void {
                    $inner->where('reference_type', PosOrder::class)->where('reference_id', $order->id);
                })->orWhere(function ($inner) use ($refundIds): void {
                    $inner->where('reference_type', PosRefund::class)->whereIn('reference_id', $refundIds);
                });
            })
            ->selectRaw('source_line_id, SUM(quantity_in) as total')
            ->groupBy('source_line_id')
            ->pluck('total', 'source_line_id')
            ->map(fn ($total): string => (string) $total)
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function reconciledVarianceQuantities(PosOrder $order): array
    {
        return PosStockVariance::query()
            ->where('pos_order_id', $order->id)
            ->whereIn('status', [
                PosStockVariance::STATUS_RESOLVED_VIA_RECEIPT,
                PosStockVariance::STATUS_RESOLVED_VIA_TRANSFER,
                PosStockVariance::STATUS_RESOLVED_VIA_INBOUND_ADJUSTMENT,
                PosStockVariance::STATUS_RESOLVED_VIA_STOCKTAKE,
            ])
            ->selectRaw('pos_order_item_id, SUM(shortage_quantity) as total')
            ->groupBy('pos_order_item_id')
            ->pluck('total', 'pos_order_item_id')
            ->map(fn ($total): string => (string) $total)
            ->all();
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
     * Serap porsi retur fisik yang tidak pernah keluar gudang ke varians `pending_review` yang sudah
     * dikunci. Tanpa StockMovement (nol stok hantu); nilai provisional COGS dibalik ke kliring 21160.
     *
     * @param  Collection<int, PosStockVariance>  $variances
     * @param  array<int, string>  $shortages  pos_refund_item_id => quantity
     * @return array{0: string, 1: Collection<int, PosStockVariance>}
     */
    private function absorbShortageIntoVariances(PosRefund $refund, Collection $variances, array $shortages, int $supervisorId): array
    {
        $total = '0.00';
        $absorbed = new Collection;

        foreach ($refund->items()->orderBy('id')->get() as $refundItem) {
            $remaining = BcMath::round($shortages[(int) $refundItem->id] ?? '0.00', 2);

            if (bccomp($remaining, '0.00', 2) <= 0) {
                continue;
            }

            foreach ($variances as $variance) {
                if (bccomp($remaining, '0.00', 2) <= 0) {
                    break;
                }

                if ((int) $variance->pos_order_item_id !== (int) $refundItem->pos_order_item_id) {
                    continue;
                }

                $available = BcMath::round((string) $variance->shortage_quantity, 2);

                if (bccomp($available, '0.00', 2) <= 0) {
                    continue;
                }

                $take = bccomp($available, $remaining, 2) <= 0 ? $available : $remaining;
                $provisional = BcMath::round((string) $variance->provisional_cogs_amount, 2);
                $amount = bccomp($take, $available, 2) === 0
                    ? $provisional
                    : BcMath::round(bcdiv(bcmul($provisional, $take, 8), $available, 8), 2);
                $amount = bccomp($amount, $provisional, 2) > 0 ? $provisional : $amount;

                $leftQuantity = bcsub($available, $take, 2);
                $leftAmount = bcsub($provisional, $amount, 2);
                $resolved = bccomp($leftQuantity, '0.00', 2) <= 0;

                $variance->forceFill([
                    'shortage_quantity' => $leftQuantity,
                    'provisional_cogs_amount' => $leftAmount,
                    'status' => $resolved ? PosStockVariance::STATUS_VOIDED : $variance->status,
                    'resolved_by' => $resolved ? $supervisorId : $variance->resolved_by,
                    'resolved_at' => $resolved ? now() : $variance->resolved_at,
                    'notes' => $resolved ? "POS refund {$refund->refund_number}" : $variance->notes,
                ])->save();

                $total = bcadd($total, $amount, 2);
                $remaining = bcsub($remaining, $take, 2);

                if (! $absorbed->contains('id', $variance->id)) {
                    $absorbed->push($variance);
                }
            }

            if (bccomp($remaining, '0.00', 2) > 0) {
                throw ApiErrorException::translated(422, 'pos.refund_exceeds_order', 'pos.refund_exceeds_order');
            }
        }

        return [$total, $absorbed];
    }

    /**
     * @param  array{dpp_amount: string, tax_amount: string, revenue_amount: string, grand_total: string, cogs_physical: string, discount_slice: string, rounding_slice: string, physical_quantities: list<string>, shortage_quantities: list<string>, items: list<array<string, mixed>>}  $lines
     * @param  list<array<string, mixed>>  $creditLines
     */
    private function postJournal(
        PosRefund $refund,
        PosOrder $order,
        string $postingDate,
        array $lines,
        string $mode,
        string $cogsShortage,
        array $creditLines,
    ): JournalEntry {
        $branchId = (int) $refund->branch_id;
        $memo = "POS Refund {$refund->refund_number}";
        $journalLines = [];

        $revenue = $this->resolveControlAccount->execute(self::REVENUE_ACCOUNT_CODE, $postingDate);
        $journalLines[] = $this->line($revenue->id, $branchId, $lines['revenue_amount'], '0.00', $memo);

        if (bccomp($lines['tax_amount'], '0.00', 2) > 0) {
            $vat = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'tax_ppn_output_default_account_id',
                $postingDate,
                'accounting.gl_setting_not_configured',
            );
            $journalLines[] = $this->line($vat->id, $branchId, $lines['tax_amount'], '0.00', $memo);
        }

        if (bccomp($lines['discount_slice'], '0.00', 2) > 0) {
            $discount = $this->resolveControlAccount->execute(self::DISCOUNT_ACCOUNT_CODE, $postingDate);
            $journalLines[] = $this->line($discount->id, $branchId, '0.00', $lines['discount_slice'], $memo);
        }

        if (bccomp($lines['rounding_slice'], '0.00', 2) > 0) {
            $overage = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'pos_cash_overage_account_id',
                $postingDate,
                'accounting.gl_setting_not_configured',
            );
            $journalLines[] = $this->line($overage->id, $branchId, $lines['rounding_slice'], '0.00', $memo);
        } elseif (bccomp($lines['rounding_slice'], '0.00', 2) < 0) {
            $shortage = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'pos_cash_shortage_account_id',
                $postingDate,
                'accounting.gl_setting_not_configured',
            );
            $journalLines[] = $this->line($shortage->id, $branchId, '0.00', bcmul($lines['rounding_slice'], '-1', 2), $memo);
        }

        foreach ($creditLines as $creditLine) {
            $journalLines[] = $creditLine;
        }

        if ($mode === PosRefund::MODE_PRODUCT_RETURN) {
            $cogs = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $postingDate);

            if (bccomp($lines['cogs_physical'], '0.00', 2) > 0) {
                $inventory = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $postingDate);
                $journalLines[] = $this->line($inventory->id, $branchId, $lines['cogs_physical'], '0.00', $memo);
                $journalLines[] = $this->line($cogs->id, $branchId, '0.00', $lines['cogs_physical'], $memo);
            }

            if (bccomp($cogsShortage, '0.00', 2) > 0) {
                $clearing = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'pos_inventory_shortage_clearing_account_id',
                    $postingDate,
                    'accounting.gl_setting_not_configured',
                );
                $journalLines[] = $this->line($clearing->id, $branchId, $cogsShortage, '0.00', $memo);
                $journalLines[] = $this->line($cogs->id, $branchId, '0.00', $cogsShortage, $memo);
            }
        }

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $postingDate,
            'reference' => $refund->refund_number,
            'description' => __('accounting_posting.journal_description_pos_refund', [
                'number' => $order->order_number,
            ]),
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PosRefund::class,
            'source_id' => $refund->id,
            'branch_id' => $branchId,
            'lines' => $journalLines,
        ]);

        $refund->forceFill(['journal_entry_id' => $journal->id])->save();

        return $journal;
    }

    /**
     * Alokasi kredit refund: kliring pembayaran non-tunai settled lebih dulu (dibatasi sisa yang
     * belum pernah direfund), baru laci kas. Porsi tunai inilah yang mengurangi expected cash.
     *
     * @return array{lines: list<array<string, mixed>>, cash: string}
     */
    private function creditAllocations(
        PosTerminal $terminal,
        PosOrder $order,
        string $postingDate,
        string $grandTotal,
        string $previousTotal,
    ): array {
        $branchId = (int) $order->branch_id;
        $memo = "POS Refund {$order->order_number}";
        $payments = $order->payments()
            ->with('paymentIntent')
            ->orderBy('id')
            ->get()
            ->filter(fn (PosPayment $payment): bool => $payment->payment_intent_id === null
                || in_array($payment->paymentIntent?->status, self::SETTLED_INTENT_STATUSES, true))
            ->values();

        $nonCash = $payments
            ->filter(fn (PosPayment $payment): bool => $payment->payment_method !== PosPayment::METHOD_CASH)
            ->values();

        $totalNonCash = '0.00';

        foreach ($nonCash as $payment) {
            $totalNonCash = bcadd($totalNonCash, (string) $payment->amount, 2);
        }

        $consumedBefore = bccomp($previousTotal, $totalNonCash, 2) < 0 ? $previousTotal : $totalNonCash;
        $capacity = bcsub($totalNonCash, $consumedBefore, 2);
        $capacity = bccomp($capacity, '0.00', 2) < 0 ? '0.00' : $capacity;
        $nonCashAllocation = bccomp($capacity, $grandTotal, 2) < 0 ? $capacity : $grandTotal;
        $windowEnd = bcadd($consumedBefore, $nonCashAllocation, 2);
        $allocations = [];
        $cursor = '0.00';

        foreach ($nonCash as $payment) {
            if (bccomp($windowEnd, $consumedBefore, 2) <= 0) {
                break;
            }

            $start = $cursor;
            $end = bcadd($cursor, (string) $payment->amount, 2);
            $from = bccomp($start, $consumedBefore, 2) > 0 ? $start : $consumedBefore;
            $to = bccomp($end, $windowEnd, 2) < 0 ? $end : $windowEnd;

            if (bccomp($to, $from, 2) > 0) {
                $account = $this->resolveControlAccount->resolveLeafCounterpart($payment->targetAccount, $postingDate)
                    ?? $this->resolveControlAccount->resolveEntryDateSettingAccount(
                        'payment_gateway_clearing_account_id',
                        $postingDate,
                        'accounting.gl_setting_not_configured',
                    );
                $allocations[(int) $account->id] = bcadd($allocations[(int) $account->id] ?? '0.00', bcsub($to, $from, 2), 2);
            }

            $cursor = $end;
        }

        $lines = [];
        $allocated = '0.00';

        foreach ($allocations as $accountId => $amount) {
            if (bccomp($amount, '0.00', 2) <= 0) {
                continue;
            }

            $lines[] = $this->line($accountId, $branchId, '0.00', $amount, $memo);
            $allocated = bcadd($allocated, $amount, 2);
        }

        $cash = bcsub($grandTotal, $allocated, 2);

        if (bccomp($cash, '0.00', 2) > 0) {
            $cashAccount = $this->resolveControlAccount->resolveLeafCounterpart($terminal->cashDrawerAccount, $postingDate);

            if ($cashAccount === null) {
                throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                    'setting' => 'pos_terminals.cash_drawer_account_id',
                ]);
            }

            $lines[] = $this->line($cashAccount->id, $branchId, '0.00', $cash, $memo);
        } else {
            $cash = '0.00';
        }

        return ['lines' => $lines, 'cash' => $cash];
    }

    private function reduceExpectedCash(PosShift $shift, string $cash): void
    {
        if (bccomp($cash, '0.00', 2) <= 0) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcsub((string) $shift->expected_cash_amount, $cash, 2),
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
