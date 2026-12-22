<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\Concerns\CalculatesPosOrderLines;
use App\Actions\Pos\Concerns\WritesPosOrderItems;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\DocumentLotAllocation;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Sinkronisasi batch pesanan offline POS native (T6C-POS-PR8, #1259; blueprint §5.1 #17/#18,
 * §5.4 Masalah 1 & 2).
 *
 * Prinsip *Sync-Never-Drops-Revenue*: transaksi kasir yang sudah menyerahkan barang dan menerima
 * uang tidak pernah ditolak karena stok/lot kurang atau periode GL tertutup.
 *
 * - Idempoten mutlak atas `(company_id, client_idempotency_key)`: replay mengembalikan pesanan
 *   eksisting tanpa movement/jurnal kedua.
 * - `transacted_at` menentukan masa pajak (`tax_period_year`/`tax_period_month`), sedangkan
 *   `effective_posting_date` dari ResolveEffectivePostingDateAction menentukan tanggal GL dan
 *   `StockMovement::$moved_at`. B2B yang melewati periode tertutup ditandai
 *   `pending_closed_period_review` (bukan 422).
 * - Stok dialokasikan parsial tanpa lot negatif. Kekurangan menjadi `pos_stock_variances`
 *   `pending_review` dengan jurnal HPP sementara `Dr 51000 / Cr 21160`; porsi teralokasi tetap
 *   `Dr 51000 / Cr 11300` sehingga nilai GL 11300 selalu sama dengan kartu stok.
 * - Bila tidak ada periode terbuka atau akun COA tahun fiskal baru belum terpetakan, pesanan,
 *   item, dan pembayaran tetap disimpan penuh dengan status `late_period_review`.
 */
class SyncOfflinePosOrderAction
{
    use CalculatesPosOrderLines, WritesPosOrderItems;

    /** Metode non-tunai manual yang buktinya dapat disusulkan setelah sync. */
    private const MANUAL_PROOF_METHODS = [
        PosPayment::METHOD_QRIS_STATIC,
        PosPayment::METHOD_CARD_EDC,
        PosPayment::METHOD_BANK_TRANSFER,
    ];

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly PostPosOrderJournalAction $postJournal,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly PromoteChunkedUploadAction $promoteUpload,
        private readonly StockPostingService $stock,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return list<array{sync_outcome: string, order: PosOrder}>
     */
    public function execute(PosTerminal $terminal, array $orders, ?User $cashier = null, string $mode = 'checkout'): array
    {
        $results = [];

        foreach ($orders as $payload) {
            // Hormati `mode` per pesanan (mis. open bill yang dikirim ke /orders/sync).
            $payloadMode = (string) ($payload['mode'] ?? $mode);

            try {
                $results[] = DB::transaction(fn (): array => $this->syncOne($terminal, $payload, $cashier, $payloadMode));
            } catch (QueryException $exception) {
                $existing = $this->isDuplicateKey($exception)
                    ? PosOrder::query()
                        ->where('company_id', $terminal->company_id)
                        ->where('client_idempotency_key', (string) ($payload['client_idempotency_key'] ?? ''))
                        ->first()
                    : null;

                if ($existing === null) {
                    throw $exception;
                }

                $results[] = [
                    'sync_outcome' => 'already_synced',
                    'order' => $existing->load($this->posOrderRelations()),
                ];
            }
        }

        return $results;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            || (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sync_outcome: string, order: PosOrder}
     */
    private function syncOne(PosTerminal $terminal, array $data, ?User $cashier, string $mode): array
    {
        $existing = PosOrder::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', (string) $data['client_idempotency_key'])
            ->first();

        if ($existing !== null) {
            return [
                'sync_outcome' => 'already_synced',
                'order' => $existing->load($this->posOrderRelations()),
            ];
        }

        $shift = $this->resolveShift($terminal, $data['pos_shift_id'] ?? null);

        if ($shift === null) {
            throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
        }

        $isOpenBill = $mode === 'open_bill';
        $transactedAt = Carbon::createFromFormat('Y-m-d H:i:s', (string) $data['transacted_at']);
        $postingDate = $this->resolvePostingDate->execute($transactedAt, (int) $terminal->company_id);
        $effectiveDate = $postingDate ?? $transactedAt->toDateString();
        $taxTreatment = (string) ($data['tax_treatment'] ?? PosOrder::TAX_TREATMENT_DIGUNGGUNG);
        $shiftedPeriod = $postingDate !== null
            && Carbon::parse($postingDate)->format('Y-m') !== $transactedAt->format('Y-m');
        $taxStatus = $taxTreatment === PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE
            && ($shiftedPeriod || $postingDate === null)
                ? PosOrder::TAX_STATUS_PENDING_CLOSED_PERIOD_REVIEW
                : PosOrder::TAX_STATUS_READY;

        $totals = $this->calculatePosOrderLines(
            array_values($data['items']),
            $data['discount_amount'] ?? '0',
            $transactedAt,
            (int) $terminal->company_id,
            (int) $terminal->rounding_step,
        );

        $paymentSummary = $isOpenBill
            ? $this->emptyPaymentSummary()
            : $this->preparePayments($terminal, array_values($data['payments'] ?? []), $totals['grand_total']);

        // Penjaga kronologis: movement offline selalu jatuh setelah movement terakhir pada scope
        // (produk, gudang) pesanan ini dan setelah `now()`. Tanggal final diverifikasi ulang lewat
        // ResolveEffectivePostingDateAction agar `record()` tidak pernah melempar 422 periode terkunci.
        $movementMovedAt = $isOpenBill
            ? null
            : $this->resolveMovementMovedAt($terminal, $totals['lines'], $effectiveDate);

        $allocations = $isOpenBill
            ? $this->emptyAllocations($totals['lines'], false)
            : $this->planStockAllocations(
                $terminal,
                $totals['lines'],
                $movementMovedAt ?? Carbon::parse($effectiveDate)->startOfDay(),
            );

        $late = ! $isOpenBill && (
            $postingDate === null
            || $movementMovedAt === null
            || ! $this->postingAccountsAvailable($terminal, $effectiveDate, $totals, $paymentSummary['plans'], $allocations)
        );

        if ($late) {
            $allocations = $this->emptyAllocations($totals['lines'], true);
            $totals['lines'] = $this->applyAllocationLotStatuses($totals['lines'], $allocations);
        }

        $hasShortage = false;

        foreach ($allocations as $allocation) {
            if (bccomp($allocation['shortage'], '0.00', 2) > 0) {
                $hasShortage = true;

                break;
            }
        }

        $cashierId = $cashier instanceof User ? $cashier->id : $shift->cashier_user_id;

        $order = PosOrder::query()->create([
            'company_id' => $terminal->company_id,
            'branch_id' => $terminal->branch_id,
            'warehouse_id' => $terminal->warehouse_id,
            'pos_terminal_id' => $terminal->id,
            'pos_shift_id' => $shift->id,
            'order_number' => $this->numbers->execute(
                'pos_order',
                'POS',
                (int) $terminal->branch_id,
                $transactedAt,
                (int) $terminal->company_id,
            ),
            'client_ref_id' => $data['client_ref_id'] ?? null,
            'client_idempotency_key' => (string) $data['client_idempotency_key'],
            'cashier_user_id' => $cashierId,
            'customer_id' => $this->resolvePosCustomerId($terminal, $data['customer_id'] ?? null),
            'tax_treatment' => $taxTreatment,
            'counterparty_name' => $data['counterparty_name'] ?? null,
            'counterparty_npwp_16' => $data['counterparty_npwp_16'] ?? null,
            'counterparty_nik' => $data['counterparty_nik'] ?? null,
            'counterparty_nitku_22' => $data['counterparty_nitku_22'] ?? null,
            'counterparty_address' => $data['counterparty_address'] ?? null,
            'transacted_at' => $transactedAt,
            'effective_posting_date' => $effectiveDate,
            'tax_period_year' => (int) $transactedAt->format('Y'),
            'tax_period_month' => (int) $transactedAt->format('n'),
            'tax_status' => $taxStatus,
            'status' => $isOpenBill
                ? PosOrder::STATUS_OPEN_BILL
                : ($late ? PosOrder::STATUS_LATE_PERIOD_REVIEW : PosOrder::STATUS_COMPLETED),
            'stock_reconciliation_status' => $late || $hasShortage
                ? PosOrder::STOCK_SHORTAGE_PENDING
                : PosOrder::STOCK_ALLOCATED,
            'subtotal' => $totals['subtotal'],
            'discount_amount' => $totals['discount_amount'],
            'dpp_amount' => $totals['dpp_amount'],
            'tax_amount' => $totals['tax_amount'],
            'rounding_amount' => $totals['rounding_amount'],
            'grand_total' => $totals['grand_total'],
            'paid_total' => $paymentSummary['paid_total'],
            'change_amount' => $paymentSummary['change'],
            'notes' => $data['notes'] ?? null,
        ]);

        $this->replacePosOrderItems($order, $totals['lines']);

        if ($isOpenBill) {
            return [
                'sync_outcome' => 'open_bill_synced',
                'order' => $order->refresh()->load($this->posOrderRelations()),
            ];
        }

        $this->persistPayments($terminal, $order, $paymentSummary['plans'], $transactedAt, $effectiveDate, $late);
        $this->addExpectedCash($shift, $paymentSummary['cash_net']);

        if ($late) {
            return [
                'sync_outcome' => 'late_period_review',
                'order' => $order->refresh()->load($this->posOrderRelations()),
            ];
        }

        $cogsTotal = $this->postAllocatedStock($order, $allocations, $movementMovedAt);
        $provisionalTotal = $this->persistStockVariances($order, $allocations);

        $order->forceFill([
            'cogs_total' => $cogsTotal,
            'stock_reconciliation_status' => $hasShortage
                ? PosOrder::STOCK_SHORTAGE_PENDING
                : PosOrder::STOCK_ALLOCATED,
        ])->save();

        $this->postJournal->execute($order->refresh());
        $this->postProvisionalCogsJournal($order, $provisionalTotal, $effectiveDate);

        return [
            'sync_outcome' => 'synced',
            'order' => $order->refresh()->load($this->posOrderRelations()),
        ];
    }

    private function resolveShift(PosTerminal $terminal, mixed $shiftId): ?PosShift
    {
        // `pos_shift_id` eksplisit harus milik terminal & perusahaan ini; hanya nilai null yang
        // boleh jatuh ke shift terbuka terminal (anti-IDOR lintas perusahaan/terminal).
        if ($shiftId !== null && $shiftId !== '') {
            $explicit = is_numeric($shiftId) && (int) $shiftId > 0
                ? PosShift::query()
                    ->whereKey((int) $shiftId)
                    ->where('pos_terminal_id', $terminal->id)
                    ->where('company_id', $terminal->company_id)
                    ->where('branch_id', $terminal->branch_id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if ($explicit === null) {
                throw ValidationException::withMessages([
                    'pos_shift_id' => __('pos.shift_not_found'),
                ]);
            }

            return $explicit;
        }

        $open = PosShift::query()
            ->where('pos_terminal_id', $terminal->id)
            ->where('status', PosShift::STATUS_OPEN)
            ->lockForUpdate()
            ->first();

        if ($open !== null) {
            return $open;
        }

        return PosShift::query()
            ->where('pos_terminal_id', $terminal->id)
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Tanggal movement efektif untuk seluruh scope pesanan: max(now, effectiveDate, movement terakhir
     * pada scope produk+gudang), lalu diverifikasi/dimajukan ke periode terbuka oleh
     * ResolveEffectivePostingDateAction. Null berarti tidak ada periode terbuka sehingga pesanan
     * wajib dikarantina `late_period_review` (bukan 422 period_closings.posting_locked).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function resolveMovementMovedAt(PosTerminal $terminal, array $lines, string $effectiveDate): ?Carbon
    {
        $productIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['product_id'],
            $lines,
        )));

        $candidate = Carbon::parse($effectiveDate)->startOfDay();
        $now = now();

        if ($now->gt($candidate)) {
            $candidate = $now->copy();
        }

        $latest = StockMovement::query()
            ->whereIn('product_id', $productIds)
            ->where('warehouse_id', (int) $terminal->warehouse_id)
            ->max('moved_at');

        if ($latest !== null) {
            $latestAt = Carbon::parse($latest);

            if ($latestAt->gt($candidate)) {
                $candidate = $latestAt;
            }
        }

        $resolved = $this->resolvePostingDate->execute($candidate, (int) $terminal->company_id);

        if ($resolved === null) {
            return null;
        }

        $resolvedAt = Carbon::parse($resolved)->startOfDay();

        return $resolvedAt->gt($candidate) ? $resolvedAt : $candidate;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $allocations
     * @return list<array<string, mixed>>
     */
    private function applyAllocationLotStatuses(array $lines, array $allocations): array
    {
        foreach ($lines as $index => $line) {
            $lines[$index]['lot_reconciliation_status'] = (string) $allocations[$index]['lot_status'];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return array{
     *     plans: list<array{
     *         method: string,
     *         amount: string,
     *         mdr: string,
     *         net: string,
     *         primary_account: Account,
     *         external_reference: string|null,
     *         upload_id: string|null
     *     }>,
     *     cash_total: string,
     *     paid_total: string,
     *     change: string,
     *     cash_net: string
     * }
     */
    private function preparePayments(PosTerminal $terminal, array $payments, string $grandTotal): array
    {
        if ($payments === []) {
            throw ValidationException::withMessages([
                'payments' => __('pos.payments_required_for_checkout'),
            ]);
        }

        $remaining = $grandTotal;
        $cashTotal = '0.00';
        $newTotal = '0.00';
        $plans = [];

        foreach ($payments as $index => $payment) {
            $method = (string) $payment['method'];
            $amount = $this->posDecimal($payment['amount'] ?? null, "payments.{$index}.amount");
            $mdr = $this->posDecimal($payment['mdr_fee_amount'] ?? '0', "payments.{$index}.mdr_fee_amount");

            if (bccomp($amount, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.amount" => __('pos.payment_amount_must_be_positive'),
                ]);
            }

            if ($method === PosPayment::METHOD_CASH && bccomp($mdr, '0.00', 2) > 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.mdr_fee_amount" => __('pos.cash_mdr_not_allowed'),
                ]);
            }

            if (bccomp($mdr, $amount, 2) > 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.mdr_fee_amount" => __('pos.mdr_exceeds_amount'),
                ]);
            }

            if ($method === PosPayment::METHOD_CASH) {
                $cashTotal = bcadd($cashTotal, $amount, 2);
                $covered = bccomp($amount, $remaining, 2) >= 0 ? $remaining : $amount;
                $remaining = bcsub($remaining, $covered, 2);
            } else {
                if (bccomp($amount, $remaining, 2) > 0) {
                    throw ApiErrorException::translated(422, 'pos.payment_exceeds_remaining', 'pos.payment_exceeds_remaining');
                }

                $remaining = bcsub($remaining, $amount, 2);
            }

            $uploadId = isset($payment['upload_id']) && $payment['upload_id'] !== ''
                ? (string) $payment['upload_id']
                : null;

            $plans[] = [
                'method' => $method,
                'amount' => $amount,
                'mdr' => $mdr,
                'net' => bcsub($amount, $mdr, 2),
                'primary_account' => $this->paymentTargetAccount($terminal, $method),
                'external_reference' => isset($payment['external_reference'])
                    ? (string) $payment['external_reference']
                    : null,
                'upload_id' => $uploadId,
            ];

            $newTotal = bcadd($newTotal, $amount, 2);
        }

        if (bccomp($newTotal, $grandTotal, 2) < 0) {
            throw ValidationException::withMessages([
                'payments' => __('pos.payments_required_for_checkout'),
            ]);
        }

        $change = bcsub($newTotal, $grandTotal, 2);

        if (bccomp($change, $cashTotal, 2) > 0) {
            throw new LogicException('POS change amount exceeds cash received.');
        }

        return [
            'plans' => $plans,
            'cash_total' => $cashTotal,
            'paid_total' => $newTotal,
            'change' => $change,
            'cash_net' => bcsub($cashTotal, $change, 2),
        ];
    }

    /**
     * @return array{plans: list<array<string, mixed>>, cash_total: string, paid_total: string, change: string, cash_net: string}
     */
    private function emptyPaymentSummary(): array
    {
        return [
            'plans' => [],
            'cash_total' => '0.00',
            'paid_total' => '0.00',
            'change' => '0.00',
            'cash_net' => '0.00',
        ];
    }

    private function paymentTargetAccount(PosTerminal $terminal, string $method): Account
    {
        $account = $method === PosPayment::METHOD_CASH
            ? $terminal->cashDrawerAccount
            : Account::query()->find((int) Setting::get('payment_gateway_clearing_account_id'));

        if (! $account instanceof Account) {
            throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                'setting' => $method === PosPayment::METHOD_CASH
                    ? 'pos_terminals.cash_drawer_account_id'
                    : 'payment_gateway_clearing_account_id',
            ]);
        }

        return $account;
    }

    /**
     * Rencana alokasi stok/lot/serial per baris pesanan. Semua baris produk dikunci `id ASC`
     * lebih dulu, lalu lot/serial juga `id ASC` agar dua sync paralel tidak deadlock.
     *
     * Pool stok/lot/serial dilacak per `product_id` di dalam loop: dua baris SKU sama (atau serial
     * yang sama dipindai di dua baris) tidak boleh sama-sama mengklaim stok fisik yang sama.
     * Filter kedaluwarsa lot memakai tanggal movement efektif (bukan `effective_posting_date`) agar
     * konsisten 100% dengan AllocateStockLotsService::pickingQuery().
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{
     *     requested: string,
     *     allocated: string,
     *     shortage: string,
     *     lot_status: string,
     *     serials: list<array{
     *         serial_number: string,
     *         product_serial_id: int,
     *         product_lot_id: int|null,
     *         lot_number: string|null,
     *         expiry_date: string|null
     *     }>
     * }>
     */
    private function planStockAllocations(PosTerminal $terminal, array $lines, CarbonInterface $movementMovedAt): array
    {
        $productIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['product_id'],
            $lines,
        )));

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->visibleToCompany((int) $terminal->company_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $plans = [];
        $plannedByProduct = [];
        $claimedSerialIds = [];

        foreach ($lines as $index => $line) {
            $product = $products->get((int) $line['product_id']);

            if (! $product instanceof Product) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => __('pos.product_not_found'),
                ]);
            }

            $productId = (int) $product->id;
            $planned = $plannedByProduct[$productId] ?? '0.00';
            $requested = (string) $line['quantity'];
            $allocated = '0.00';
            $serials = [];
            $chronologicalAvailable = $this->chronologicalAvailable(
                $productId,
                (int) $terminal->warehouse_id,
                $movementMovedAt,
            );
            $chronologicalRemaining = bcsub($chronologicalAvailable, $planned, 2);

            if (bccomp($chronologicalRemaining, '0.00', 2) < 0) {
                $chronologicalRemaining = '0.00';
            }

            if ($product->usesSerialTracking()) {
                if (bccomp(bcmod($requested, '1', 2), '0.00', 2) !== 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => __('pos.serial_quantity_must_be_integer'),
                    ]);
                }

                $scanned = array_values(array_filter(array_map(
                    static fn (mixed $serial): string => trim((string) $serial),
                    $line['scanned_serial_numbers'] ?? [],
                )));

                if ($scanned !== []) {
                    $matched = ProductSerial::query()
                        ->with('lot')
                        ->where('product_id', $product->id)
                        ->where('warehouse_id', $terminal->warehouse_id)
                        ->where('status', ProductSerial::STATUS_IN_STOCK)
                        ->whereIn('serial_number', $scanned)
                        ->when($claimedSerialIds !== [], fn ($query) => $query->whereNotIn('id', array_keys($claimedSerialIds)))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $matchedCount = number_format($matched->count(), 2, '.', '');
                    $allocated = bccomp($requested, $matchedCount, 2) < 0 ? $requested : $matchedCount;

                    if (bccomp($allocated, $chronologicalRemaining, 2) > 0) {
                        $allocated = $chronologicalRemaining;
                    }

                    foreach ($matched->take((int) $allocated) as $serial) {
                        $claimedSerialIds[(int) $serial->id] = true;
                        $serials[] = [
                            'serial_number' => (string) $serial->serial_number,
                            'product_serial_id' => (int) $serial->id,
                            'product_lot_id' => $serial->product_lot_id !== null ? (int) $serial->product_lot_id : null,
                            'lot_number' => $serial->lot?->lot_number,
                            'expiry_date' => $serial->lot?->expiry_date?->toDateString(),
                        ];
                    }
                }
            } elseif ($product->usesLotTracking()) {
                $lots = ProductLot::query()
                    ->where('warehouse_id', $terminal->warehouse_id)
                    ->where('product_id', $product->id)
                    ->where('status', ProductLot::STATUS_ACTIVE)
                    ->whereColumn('qty_on_hand', '>', 'qty_reserved')
                    ->where(fn ($query) => $query
                        ->whereNull('expiry_date')
                        ->orWhere('expiry_date', '>=', $movementMovedAt->toDateString()))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $available = '0.00';

                foreach ($lots as $lot) {
                    $available = bcadd($available, $lot->availableQuantity(), 2);
                }

                $available = bcsub($available, $planned, 2);

                if (bccomp($available, $chronologicalRemaining, 2) > 0) {
                    $available = $chronologicalRemaining;
                }

                if (bccomp($available, '0.00', 2) < 0) {
                    $available = '0.00';
                }

                $allocated = bccomp($available, $requested, 2) < 0 ? $available : $requested;
            } else {
                $allocated = bccomp($chronologicalRemaining, $requested, 2) < 0
                    ? $chronologicalRemaining
                    : $requested;
            }

            if (bccomp($allocated, '0.00', 2) < 0) {
                $allocated = '0.00';
            }

            $plannedByProduct[$productId] = bcadd($planned, $allocated, 2);

            $shortage = bcsub($requested, $allocated, 2);
            $lotStatus = ! $product->requiresTracking()
                ? PosOrderItem::LOT_NOT_APPLICABLE
                : (bccomp($shortage, '0.00', 2) > 0
                    ? PosOrderItem::LOT_PENDING_ASSIGNMENT
                    : PosOrderItem::LOT_ALLOCATED);

            $plans[] = [
                'requested' => $requested,
                'allocated' => $allocated,
                'shortage' => $shortage,
                'lot_status' => $lotStatus,
                'serials' => $serials,
            ];
        }

        return $plans;
    }

    /**
     * Kuantitas yang aman secara kronologis: saldo akhir dan saldo berjalan minimum sejak tanggal
     * movement efektif. Movement offline bertanggal mundur tidak boleh membuat saldo berjalan
     * negatif (mis. stok sudah terpakai transaksi online setelah tanggal transaksi kasir).
     */
    private function chronologicalAvailable(int $productId, int $warehouseId, CarbonInterface $from): string
    {
        $current = bcadd((string) (StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('balance_after') ?? '0'), '0', 2);

        if (bccomp($current, '0.00', 2) < 0) {
            return '0.00';
        }

        $balances = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('moved_at', '>=', $from->copy()->startOfDay())
            ->orderBy('moved_at')
            ->orderBy('id')
            ->get(['id', 'balance_after']);

        if ($balances->isEmpty()) {
            return $current;
        }

        $minimum = $current;

        foreach ($balances as $movement) {
            $balance = bcadd((string) $movement->balance_after, '0', 2);

            if (bccomp($balance, $minimum, 2) < 0) {
                $minimum = $balance;
            }
        }

        return bccomp($minimum, '0.00', 2) < 0 ? '0.00' : $minimum;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{requested: string, allocated: string, shortage: string, lot_status: string, serials: list<array<string, mixed>>}>
     */
    private function emptyAllocations(array $lines, bool $pendingTracking): array
    {
        return array_map(static function (array $line) use ($pendingTracking): array {
            $lotStatus = (string) ($line['lot_reconciliation_status'] ?? PosOrderItem::LOT_NOT_APPLICABLE);

            if ($pendingTracking && $lotStatus !== PosOrderItem::LOT_NOT_APPLICABLE) {
                $lotStatus = PosOrderItem::LOT_PENDING_ASSIGNMENT;
            }

            return [
                'requested' => (string) $line['quantity'],
                'allocated' => '0.00',
                'shortage' => '0.00',
                'lot_status' => $lotStatus,
                'serials' => [],
            ];
        }, $lines);
    }

    /**
     * @param  array<string, mixed>  $totals
     * @param  list<array<string, mixed>>  $plans
     * @param  list<array<string, mixed>>  $allocations
     */
    private function postingAccountsAvailable(
        PosTerminal $terminal,
        string $entryDate,
        array $totals,
        array $plans,
        array $allocations,
    ): bool {
        try {
            $this->resolveControlAccount->resolveVersion($entryDate);

            foreach ($plans as $plan) {
                $primary = $plan['primary_account'];

                if (! $primary instanceof Account
                    || $this->resolveControlAccount->resolveLeafCounterpart($primary, $entryDate) === null) {
                    return false;
                }
            }

            if (bccomp((string) $totals['subtotal'], '0.00', 2) > 0) {
                $this->resolveControlAccount->execute('41000', $entryDate);
            }

            if (bccomp((string) $totals['discount_amount'], '0.00', 2) > 0) {
                $this->resolveControlAccount->execute('41900', $entryDate);
            }

            if (bccomp((string) $totals['tax_amount'], '0.00', 2) > 0) {
                $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'tax_ppn_output_default_account_id',
                    $entryDate,
                    'accounting.gl_setting_not_configured',
                );
            }

            if (bccomp((string) $totals['rounding_amount'], '0.00', 2) < 0) {
                $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'pos_cash_shortage_account_id',
                    $entryDate,
                    'accounting.gl_setting_not_configured',
                );
            } elseif (bccomp((string) $totals['rounding_amount'], '0.00', 2) > 0) {
                $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'pos_cash_overage_account_id',
                    $entryDate,
                    'accounting.gl_setting_not_configured',
                );
            }

            $mdrTotal = '0.00';

            foreach ($plans as $plan) {
                $mdrTotal = bcadd($mdrTotal, (string) $plan['mdr'], 2);
            }

            if (bccomp($mdrTotal, '0.00', 2) > 0) {
                $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'payment_gateway_fee_expense_account_id',
                    $entryDate,
                    'accounting.gl_setting_not_configured',
                );
            }

            $hasAllocation = false;
            $hasShortage = false;

            foreach ($allocations as $allocation) {
                if (bccomp($allocation['allocated'], '0.00', 2) > 0) {
                    $hasAllocation = true;
                }

                if (bccomp($allocation['shortage'], '0.00', 2) > 0) {
                    $hasShortage = true;
                }
            }

            if ($hasAllocation) {
                $this->resolveControlAccount->execute('51000', $entryDate);
                $this->resolveControlAccount->execute('11300', $entryDate);
            }

            if ($hasShortage) {
                $this->resolveControlAccount->execute('51000', $entryDate);
                $this->resolveControlAccount->resolveEntryDateSettingAccount(
                    'pos_inventory_shortage_clearing_account_id',
                    $entryDate,
                    'accounting.gl_setting_not_configured',
                );
            }

            return true;
        } catch (ValidationException|ApiErrorException) {
            return false;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     */
    private function persistPayments(
        PosTerminal $terminal,
        PosOrder $order,
        array $plans,
        Carbon $paidAt,
        string $entryDate,
        bool $late,
    ): void {
        foreach ($plans as $plan) {
            $primary = $plan['primary_account'];

            // Saat karantina `late_period_review` (mis. >= 2 atau 0 CoaVersion aktif) resolusi akun
            // daun bisa melempar 422 coa_ambiguous/coa_none_active; simpan akun primer apa adanya.
            $resolved = ! $late && $primary instanceof Account
                ? $this->resolveControlAccount->resolveLeafCounterpart($primary, $entryDate)
                : null;

            [$proofStatus, $proofPath] = $this->proofState($terminal, $plan);

            PosPayment::query()->create([
                'company_id' => $terminal->company_id,
                'branch_id' => $terminal->branch_id,
                'pos_order_id' => $order->id,
                'payment_method' => (string) $plan['method'],
                'amount' => (string) $plan['amount'],
                'mdr_fee_amount' => (string) $plan['mdr'],
                'net_amount' => (string) $plan['net'],
                'target_account_id' => $resolved instanceof Account ? $resolved->id : $primary->id,
                'payment_intent_id' => null,
                'external_reference' => $plan['external_reference'],
                'proof_status' => $proofStatus,
                'proof_upload_path' => $proofPath,
                'paid_at' => $paidAt,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{0: string, 1: string|null}
     */
    private function proofState(PosTerminal $terminal, array $plan): array
    {
        if (! $terminal->require_payment_proof
            || ! in_array((string) $plan['method'], self::MANUAL_PROOF_METHODS, true)) {
            return [PosPayment::PROOF_NOT_REQUIRED, null];
        }

        if ($plan['upload_id'] !== null) {
            $path = $this->promoteUpload->execute((string) $plan['upload_id'], 'pos_payment_proof');

            return [PosPayment::PROOF_UPLOADED, $path];
        }

        return [PosPayment::PROOF_PENDING_UPLOAD, null];
    }

    private function addExpectedCash(PosShift $shift, string $cashNet): void
    {
        if ($shift->status !== PosShift::STATUS_OPEN) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcadd($this->decimalOrZero($shift->expected_cash_amount), $cashNet, 2),
        ])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $allocations
     */
    private function postAllocatedStock(PosOrder $order, array $allocations, ?CarbonInterface $movedAtOverride = null): string
    {
        $order->loadMissing('items.product');
        /** @var Collection<int, PosOrderItem> $items */
        $items = $order->items->sortBy('id')->values();

        foreach ($items as $index => $item) {
            foreach ($allocations[$index]['serials'] as $serial) {
                DocumentLotAllocation::query()->create([
                    'document_item_type' => 'pos_order_items',
                    'document_item_id' => $item->id,
                    'product_lot_id' => $serial['product_lot_id'],
                    'product_serial_id' => $serial['product_serial_id'],
                    'lot_number' => $serial['lot_number'],
                    'expiry_date' => $serial['expiry_date'],
                    'serial_number' => $serial['serial_number'],
                    'quantity' => '1.00',
                ]);
            }
        }

        $hasAllocation = false;

        foreach ($items as $index => $item) {
            if (bccomp($allocations[$index]['allocated'], '0.00', 2) > 0) {
                $hasAllocation = true;
            }

            $item->forceFill(['quantity' => $allocations[$index]['allocated']])->save();
        }

        if ($hasAllocation) {
            $this->stock->postPosSale($order, $movedAtOverride);
        }

        $order->refresh()->load('items.product');
        /** @var Collection<int, PosOrderItem> $items */
        $items = $order->items->sortBy('id')->values();

        $cogsTotal = '0.00';

        foreach ($items as $index => $item) {
            $item->forceFill([
                'quantity' => $allocations[$index]['requested'],
                'allocated_quantity' => $allocations[$index]['allocated'],
                'shortage_quantity' => $allocations[$index]['shortage'],
                'lot_reconciliation_status' => $allocations[$index]['lot_status'],
            ])->save();

            $cogsTotal = bcadd(
                $cogsTotal,
                bcmul((string) $item->allocated_quantity, (string) $item->unit_cost_snapshot, 2),
                2,
            );
        }

        return $cogsTotal;
    }

    /**
     * @param  list<array<string, mixed>>  $allocations
     */
    private function persistStockVariances(PosOrder $order, array $allocations): string
    {
        $order->loadMissing('items.product');
        /** @var Collection<int, PosOrderItem> $items */
        $items = $order->items->sortBy('id')->values();
        $total = '0.00';

        foreach ($items as $index => $item) {
            $shortage = (string) $allocations[$index]['shortage'];

            if (bccomp($shortage, '0.00', 2) <= 0) {
                continue;
            }

            $product = $item->product;
            $unitCost = $this->provisionalUnitCost((int) $item->product_id, (int) $order->warehouse_id, $product);
            $amount = bcmul($shortage, $unitCost, 2);

            PosStockVariance::query()->create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'warehouse_id' => $order->warehouse_id,
                'pos_order_id' => $order->id,
                'pos_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'tracking_mode' => (string) $product->tracking_mode,
                'shortage_quantity' => $shortage,
                'provisional_unit_cost' => $unitCost,
                'provisional_cogs_amount' => $amount,
                'status' => PosStockVariance::STATUS_PENDING_REVIEW,
                'notes' => 'Offline POS sync shortage; awaiting warehouse reconciliation.',
            ]);

            $total = bcadd($total, $amount, 2);
        }

        return $total;
    }

    private function provisionalUnitCost(int $productId, int $warehouseId, Product $product): string
    {
        $latest = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->whereNotNull('average_cost_after')
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('average_cost_after');

        if ($latest !== null) {
            return BcMath::round($this->decimalOrZero($latest), 2);
        }

        return BcMath::round($this->decimalOrZero($product->cost), 2);
    }

    private function postProvisionalCogsJournal(PosOrder $order, string $total, string $entryDate): void
    {
        if (bccomp($total, '0.00', 2) <= 0) {
            return;
        }

        $cogsAccount = $this->resolveControlAccount->execute(PostPosOrderJournalAction::COGS_ACCOUNT_CODE, $entryDate);
        $clearingAccount = $this->resolveControlAccount->resolveEntryDateSettingAccount(
            'pos_inventory_shortage_clearing_account_id',
            $entryDate,
            'accounting.gl_setting_not_configured',
        );

        $branchId = (int) $order->branch_id;
        $memo = "POS Provisional COGS {$order->order_number}";

        $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $order->order_number,
            'description' => __('accounting_posting.journal_description_pos_provisional_cogs', [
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
                    'debit' => $total,
                    'credit' => '0.00',
                    'memo' => $memo,
                ],
                [
                    'account_id' => $clearingAccount->id,
                    'branch_id' => $branchId,
                    'debit' => '0.00',
                    'credit' => $total,
                    'memo' => $memo,
                ],
            ],
        ]);
    }
}
