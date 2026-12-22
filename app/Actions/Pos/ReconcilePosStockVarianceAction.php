<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\DocumentLotAllocation;
use App\Models\JournalEntry;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosStockVariance;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockPostingService;
use App\Services\Wms\AllocateStockLotsService;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rekonsiliasi dua-mode antrean selisih stok offline POS (T6C-POS-PR11, #1265; blueprint §5.4
 * Masalah 1 butir 3 & §7.2 Owner Decision #4).
 *
 * - Replenishment Mode (`resolved_via_receipt` / `resolved_via_transfer` /
 *   `resolved_via_inbound_adjustment`): stok fisik masuk belakangan, lalu action memotong
 *   `StockMovement` keluar sebesar `shortage_quantity` dengan penjaga kronologis
 *   `moved_at = max(now(), latest_moved_at_in_scope)` agar `StockPostingService::rebuildBalances()`
 *   tidak menulis ulang `unit_cost` movement historis yang jurnal GL `11300`-nya sudah terposting.
 *   Jurnal penutup kliring memakai biaya aktual: `Dr 21160 / Cr 11300` plus selisih HPP ke `51000`.
 * - Stocktake-Absorbed Mode (`resolved_via_stocktake`): opname fisik sudah menyesuaikan stok gudang
 *   dan `11300`; action DILARANG membuat `StockMovement` kedua dan hanya mereklasifikasi GL
 *   `Dr 21160 / Cr akun selisih opname (default 51000)`.
 *
 * Seluruh nominal uang memakai BCMath skala 2 (tanpa cast float).
 */
class ReconcilePosStockVarianceAction
{
    public const MODE_RECEIPT = PosStockVariance::STATUS_RESOLVED_VIA_RECEIPT;

    public const MODE_TRANSFER = PosStockVariance::STATUS_RESOLVED_VIA_TRANSFER;

    public const MODE_INBOUND_ADJUSTMENT = PosStockVariance::STATUS_RESOLVED_VIA_INBOUND_ADJUSTMENT;

    public const MODE_STOCKTAKE = PosStockVariance::STATUS_RESOLVED_VIA_STOCKTAKE;

    public const PERMISSION_OVERRIDE_EXPIRED = 'product_lot.override_expired';

    private const INVENTORY_ACCOUNT_CODE = '11300';

    private const COGS_ACCOUNT_CODE = '51000';

    private const CLEARING_SETTING_KEY = 'pos_inventory_shortage_clearing_account_id';

    private const DOCUMENT_ITEM_TYPE = 'pos_stock_variances';

    /**
     * @var list<string>
     */
    private const REPLENISHMENT_MODES = [
        self::MODE_RECEIPT,
        self::MODE_TRANSFER,
        self::MODE_INBOUND_ADJUSTMENT,
    ];

    public function __construct(
        private readonly StockPostingService $stock,
        private readonly AllocateStockLotsService $lots,
        private readonly ResolveControlAccountAction $accounts,
        private readonly ResolveEffectivePostingDateAction $postingDate,
        private readonly CreateJournalEntryAction $journal,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosStockVariance $variance, array $data, User $actor): PosStockVariance
    {
        return DB::transaction(function () use ($variance, $data, $actor): PosStockVariance {
            $locked = PosStockVariance::query()
                ->whereKey($variance->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PosStockVariance::STATUS_PENDING_REVIEW) {
                throw ApiErrorException::translated(
                    409,
                    'pos.stock_variance_already_resolved',
                    'pos.stock_variance_already_resolved',
                );
            }

            $mode = (string) ($data['resolution_mode'] ?? '');

            if (! in_array($mode, [...self::REPLENISHMENT_MODES, self::MODE_STOCKTAKE], true)) {
                throw ValidationException::withMessages([
                    'resolution_mode' => ['Invalid resolution mode.'],
                ]);
            }

            $order = PosOrder::query()
                ->whereKey($locked->pos_order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($order->status, [PosOrder::STATUS_VOIDED, PosOrder::STATUS_CANCELLED], true)) {
                throw ApiErrorException::translated(
                    409,
                    'pos.stock_variance_order_not_reconcilable',
                    'pos.stock_variance_order_not_reconcilable',
                );
            }

            $item = PosOrderItem::query()
                ->whereKey($locked->pos_order_item_id)
                ->lockForUpdate()
                ->firstOrFail();

            $product = Product::query()
                ->whereKey($locked->product_id)
                ->lockForUpdate()
                ->firstOrFail();

            $floorAt = $this->reconciliationFloorAt($locked, $order, $mode);
            $entryDate = $this->postingDate->execute($floorAt, (int) $locked->company_id);

            if ($entryDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            // Tanggal movement selalu sama dengan tanggal jurnal agar cut-off GL 11300 dan subledger
            // lot/serial tidak pernah berbeda bulan/tahun buku.
            $movedAt = $this->movementTimestamp($floorAt, $entryDate);

            $clearing = $this->accounts->resolveEntryDateSettingAccount(
                self::CLEARING_SETTING_KEY,
                $entryDate,
                'accounting.gl_setting_not_configured',
            );

            $notes = isset($data['notes']) && is_string($data['notes']) && $data['notes'] !== ''
                ? $data['notes']
                : $locked->notes;

            if ($mode === self::MODE_STOCKTAKE) {
                $journalEntry = $this->postStocktakeAbsorptionJournal($locked, $order, $clearing, $entryDate, $data);
                $this->markResolved($locked, $mode, $journalEntry, $actor, $notes);
                $this->updateOrderItem($item, $mode, '0.00');
            } else {
                $allowExpiredLot = (bool) ($data['allow_expired_lot'] ?? false);
                $this->assertReplenishmentStock($locked, $product, $movedAt, $allowExpiredLot, $actor);

                $movement = $this->postShortageMovement($locked, $order, $item, $product, $movedAt, $allowExpiredLot, $data, $actor);
                $actualCogs = bcmul((string) $locked->shortage_quantity, (string) $movement->unit_cost, 2);

                $journalEntry = $this->postReplenishmentJournal($locked, $order, $clearing, $entryDate, $actualCogs);
                $this->markResolved($locked, $mode, $journalEntry, $actor, $notes);
                $this->updateOrderItem($item, $mode, (string) $locked->shortage_quantity, (string) $movement->unit_cost);
                $order->forceFill([
                    'cogs_total' => bcadd((string) $order->cogs_total, $actualCogs, 2),
                ])->save();
            }

            $hasPending = PosStockVariance::query()
                ->where('pos_order_id', $order->id)
                ->where('status', PosStockVariance::STATUS_PENDING_REVIEW)
                ->exists();

            if (! $hasPending) {
                $order->forceFill(['stock_reconciliation_status' => PosOrder::STOCK_RECONCILED])->save();
            }

            return $locked->refresh()->load(['posOrder', 'product', 'warehouse', 'branch']);
        });
    }

    /**
     * Stok fisik + lot/serial di gudang toko harus sudah mencukupi sebelum pemotongan susulan.
     * Override lot kedaluwarsa hanya boleh bila aktor memiliki `product_lot.override_expired`.
     */
    private function assertReplenishmentStock(
        PosStockVariance $variance,
        Product $product,
        Carbon $movedAt,
        bool $allowExpiredLot,
        User $actor,
    ): void {
        if ($allowExpiredLot && $actor->employee?->hasPermission(self::PERMISSION_OVERRIDE_EXPIRED) !== true) {
            throw ApiErrorException::translated(403, 'wms.override_expired_forbidden', 'wms_api.override_expired_forbidden');
        }

        $shortage = bcadd((string) $variance->shortage_quantity, '0', 2);

        if (bccomp($shortage, '0.00', 2) <= 0) {
            throw $this->insufficientStock();
        }

        $available = bcadd((string) (StockMovement::query()
            ->where('product_id', (int) $variance->product_id)
            ->where('warehouse_id', (int) $variance->warehouse_id)
            ->lockForUpdate()
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('balance_after') ?? '0'), '0', 2);

        if (bccomp($available, $shortage, 2) < 0) {
            throw $this->insufficientStock();
        }

        if ($product->usesLotTracking()) {
            $query = ProductLot::query()
                ->where('warehouse_id', (int) $variance->warehouse_id)
                ->where('product_id', (int) $product->id)
                ->whereColumn('qty_on_hand', '>', 'qty_reserved')
                ->whereIn('status', $allowExpiredLot
                    ? [ProductLot::STATUS_ACTIVE, ProductLot::STATUS_EXPIRED]
                    : [ProductLot::STATUS_ACTIVE])
                ->orderBy('id')
                ->lockForUpdate();

            if (! $allowExpiredLot) {
                $query->where(fn ($expiry) => $expiry
                    ->whereNull('expiry_date')
                    ->orWhere('expiry_date', '>=', $movedAt->toDateString()));
            }

            $lotAvailable = '0.00';

            foreach ($query->get() as $lot) {
                $lotAvailable = bcadd($lotAvailable, $lot->availableQuantity(), 2);
            }

            if (bccomp($lotAvailable, $shortage, 2) < 0) {
                throw $this->insufficientStock();
            }
        }

        if ($product->usesSerialTracking()) {
            if (bccomp(bcmod($shortage, '1', 2), '0.00', 2) !== 0) {
                throw $this->insufficientStock();
            }

            $serialCount = ProductSerial::query()
                ->where('product_id', (int) $product->id)
                ->where('warehouse_id', (int) $variance->warehouse_id)
                ->where('status', ProductSerial::STATUS_IN_STOCK)
                ->lockForUpdate()
                ->count();

            if ($serialCount < (int) $shortage) {
                throw $this->insufficientStock();
            }
        }
    }

    private function insufficientStock(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'pos.variance_replenishment_stock_insufficient',
            'pos.variance_replenishment_stock_insufficient',
        );
    }

    /**
     * Titik awal tanggal rekonsiliasi: tidak pernah lebih awal dari tanggal transaksi POS maupun
     * movement historis pada scope (product, warehouse) agar tidak menyisipkan movement di belakang
     * `rebuildBalances()`.
     */
    private function reconciliationFloorAt(PosStockVariance $variance, PosOrder $order, string $mode): Carbon
    {
        $transactionDate = Carbon::parse(
            $order->effective_posting_date ?? $order->transacted_at ?? now(),
        )->startOfDay();
        $floorAt = now()->gt($transactionDate) ? now()->copy() : $transactionDate->copy();

        if (! in_array($mode, self::REPLENISHMENT_MODES, true)) {
            return $floorAt;
        }

        $latestMovedAt = StockMovement::query()
            ->where('product_id', (int) $variance->product_id)
            ->where('warehouse_id', (int) $variance->warehouse_id)
            ->max('moved_at');

        if ($latestMovedAt === null) {
            return $floorAt;
        }

        $latest = Carbon::parse($latestMovedAt);

        return $latest->gt($floorAt) ? $latest->copy() : $floorAt;
    }

    /**
     * `moved_at` tidak pernah mendahului tanggal jurnal, dan tanggalnya selalu identik dengan
     * `entry_date` agar filter kedaluwarsa lot sama persis dengan `AllocateStockLotsService`.
     */
    private function movementTimestamp(Carbon $floorAt, string $entryDate): Carbon
    {
        $startOfEntryDate = Carbon::parse($entryDate)->startOfDay();

        return $floorAt->gt($startOfEntryDate) ? $floorAt->copy() : $startOfEntryDate;
    }

    /**
     * Penjaga kronologis identik `StockPostingService::postLandedCost()`/`postPosSale()`:
     * movement susulan tidak pernah disisipkan di belakang movement historis pada scope
     * (product, warehouse), sehingga `rebuildBalances()` tidak menulis ulang `unit_cost` lama.
     *
     * @param  array<string, mixed>  $data
     */
    private function postShortageMovement(
        PosStockVariance $variance,
        PosOrder $order,
        PosOrderItem $item,
        Product $product,
        Carbon $movedAt,
        bool $allowExpiredLot,
        array $data,
        User $actor,
    ): StockMovement {
        $movement = StockMovement::query()->create([
            'company_id' => (int) $variance->company_id,
            'movement_type' => 'sales',
            'reference_type' => PosStockVariance::class,
            'reference_id' => $variance->id,
            'reference_number' => $order->order_number,
            'source_line_id' => (int) $variance->pos_order_item_id,
            'warehouse_id' => (int) $variance->warehouse_id,
            'product_id' => (int) $variance->product_id,
            'quantity_in' => '0.00',
            'quantity_out' => (string) $variance->shortage_quantity,
            'balance_after' => '0.00',
            'unit_cost' => '0.00',
            'notes' => 'POS stock variance replenishment reconciliation',
            'moved_at' => $movedAt,
            'created_by' => $actor->id,
        ]);

        $this->recordExplicitAllocations($variance, $item, $product, $data);
        $this->lots->allocateOutbound(
            $movement,
            $product,
            self::DOCUMENT_ITEM_TYPE,
            (int) $variance->id,
            $allowExpiredLot,
        );
        $this->stock->rebuildBalances([[(int) $variance->product_id, (int) $variance->warehouse_id]]);

        return $movement->refresh();
    }

    /**
     * Alokasi eksplisit dari payload supervisor, atau (khusus serial) hasil pindai kasir offline
     * yang kini sudah tersedia di gudang toko. `AllocateStockLotsService` tetap memvalidasi dan
     * mengunci serial/lot yang sama seperti alur POS online.
     *
     * @param  array<string, mixed>  $data
     */
    private function recordExplicitAllocations(
        PosStockVariance $variance,
        PosOrderItem $item,
        Product $product,
        array $data,
    ): void {
        DocumentLotAllocation::query()
            ->where('document_item_type', self::DOCUMENT_ITEM_TYPE)
            ->where('document_item_id', (int) $variance->id)
            ->delete();

        if ($product->usesLotTracking() && is_array($data['lot_allocations'] ?? null)) {
            foreach ($data['lot_allocations'] as $allocation) {
                if (! is_array($allocation)) {
                    continue;
                }

                DocumentLotAllocation::query()->create([
                    'document_item_type' => self::DOCUMENT_ITEM_TYPE,
                    'document_item_id' => (int) $variance->id,
                    'product_lot_id' => (int) $allocation['product_lot_id'],
                    'quantity' => (string) $allocation['quantity'],
                ]);
            }
        }

        if (! $product->usesSerialTracking()) {
            return;
        }

        $serialNumbers = is_array($data['serial_numbers'] ?? null)
            ? array_values(array_filter($data['serial_numbers'], fn (mixed $serial): bool => is_string($serial) && $serial !== ''))
            : [];

        if ($serialNumbers === []) {
            $serialNumbers = $this->scannedSerialCandidates($variance, $item);
        }

        foreach ($serialNumbers as $serialNumber) {
            DocumentLotAllocation::query()->create([
                'document_item_type' => self::DOCUMENT_ITEM_TYPE,
                'document_item_id' => (int) $variance->id,
                'serial_number' => $serialNumber,
                'quantity' => '1.00',
            ]);
        }
    }

    /**
     * Serial yang dipindai kasir saat transaksi offline, dibatasi ke serial yang benar-benar ada di
     * gudang toko dan belum terpakai. Kosong = biarkan `AllocateStockLotsService` auto-pick.
     *
     * @return list<string>
     */
    private function scannedSerialCandidates(PosStockVariance $variance, PosOrderItem $item): array
    {
        $scanned = is_array($item->scanned_serial_numbers) ? $item->scanned_serial_numbers : [];
        $limit = (int) $variance->shortage_quantity;

        if ($scanned === [] || $limit <= 0) {
            return [];
        }

        $available = ProductSerial::query()
            ->where('product_id', (int) $variance->product_id)
            ->where('warehouse_id', (int) $variance->warehouse_id)
            ->where('status', ProductSerial::STATUS_IN_STOCK)
            ->whereIn('serial_number', $scanned)
            ->pluck('serial_number')
            ->all();
        $available = array_flip($available);
        $picked = [];

        foreach ($scanned as $serialNumber) {
            if ($serialNumber === '' || ! isset($available[$serialNumber])) {
                continue;
            }

            $picked[] = $serialNumber;

            if (count($picked) >= $limit) {
                break;
            }
        }

        return $picked;
    }

    private function postReplenishmentJournal(
        PosStockVariance $variance,
        PosOrder $order,
        Account $clearing,
        string $entryDate,
        string $actualCogs,
    ): ?JournalEntry {
        $provisional = bcadd((string) $variance->provisional_cogs_amount, '0', 2);
        $difference = bcsub($actualCogs, $provisional, 2);
        $cogs = $this->accounts->execute(self::COGS_ACCOUNT_CODE, $entryDate);
        $inventory = $this->accounts->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);

        $lines = [
            [$clearing, $provisional, '0.00'],
            [$inventory, '0.00', $actualCogs],
        ];

        if (bccomp($difference, '0.00', 2) > 0) {
            $lines[] = [$cogs, $difference, '0.00'];
        } elseif (bccomp($difference, '0.00', 2) < 0) {
            $lines[] = [$cogs, '0.00', bcsub('0.00', $difference, 2)];
        }

        return $this->postJournal(
            $variance,
            $order,
            $entryDate,
            $lines,
            __('accounting_posting.journal_description_pos_stock_variance_replenishment', [
                'number' => $order->order_number,
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function postStocktakeAbsorptionJournal(
        PosStockVariance $variance,
        PosOrder $order,
        Account $clearing,
        string $entryDate,
        array $data,
    ): ?JournalEntry {
        $provisional = bcadd((string) $variance->provisional_cogs_amount, '0', 2);

        if (bccomp($provisional, '0.00', 2) === 0) {
            return null;
        }

        $counter = $this->resolveCounterAccount($data['counter_account_id'] ?? null, $clearing, $entryDate);

        return $this->postJournal(
            $variance,
            $order,
            $entryDate,
            [
                [$clearing, $provisional, '0.00'],
                [$counter, '0.00', $provisional],
            ],
            __('accounting_posting.journal_description_pos_stock_variance_stocktake_absorption', [
                'number' => $order->order_number,
            ]),
        );
    }

    /**
     * Mode stocktake tidak membuat `StockMovement`, sehingga akun lawan wajib beban (leaf postable).
     * Akun persediaan (`11300`) atau liability/revenue/equity akan memutus kesamaan GL 11300 ==
     * subledger atau menggandakan beban laba-rugi.
     */
    private function resolveCounterAccount(mixed $counterAccountId, Account $clearing, string $entryDate): Account
    {
        if ($counterAccountId === null || $counterAccountId === '') {
            $default = $this->accounts->execute(self::COGS_ACCOUNT_CODE, $entryDate);
            $counter = $this->accounts->resolveLeafCounterpart($default, $entryDate);
        } else {
            $primary = Account::query()->whereKey((int) $counterAccountId)->first();
            $counter = $primary instanceof Account
                ? $this->accounts->resolveLeafCounterpart($primary, $entryDate)
                : null;
        }

        if (! $counter instanceof Account
            || (int) $counter->id === (int) $clearing->id
            || $counter->type !== 'expense') {
            throw ApiErrorException::translated(
                422,
                'pos.stock_variance_counter_account_invalid',
                'pos.stock_variance_counter_account_invalid',
            );
        }

        return $counter;
    }

    /**
     * Baris bernilai 0.00/0.00 tidak pernah ditulis; jurnal kosong sepenuhnya dilewati agar tidak
     * ada `JournalEntry` tanpa nilai ekonomi.
     *
     * @param  list<array{0:Account,1:string,2:string}>  $lines
     */
    private function postJournal(
        PosStockVariance $variance,
        PosOrder $order,
        string $entryDate,
        array $lines,
        string $description,
    ): ?JournalEntry {
        $branchId = (int) $variance->branch_id;
        $journalLines = [];

        foreach ($lines as [$account, $debit, $credit]) {
            if (bccomp($debit, '0.00', 2) === 0 && bccomp($credit, '0.00', 2) === 0) {
                continue;
            }

            $journalLines[] = [
                'account_id' => $account->id,
                'branch_id' => $branchId,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $description,
            ];
        }

        if ($journalLines === []) {
            return null;
        }

        return $this->journal->execute([
            'entry_date' => $entryDate,
            'reference' => $order->order_number,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PosStockVariance::class,
            'source_id' => $variance->id,
            'branch_id' => $branchId,
            'lines' => $journalLines,
        ]);
    }

    private function markResolved(
        PosStockVariance $variance,
        string $mode,
        ?JournalEntry $journalEntry,
        User $actor,
        ?string $notes,
    ): void {
        $variance->forceFill([
            'status' => $mode,
            'resolution_journal_entry_id' => $journalEntry?->id,
            'resolved_by' => $actor->id,
            'resolved_at' => now(),
            'notes' => $notes,
        ])->save();
    }

    private function updateOrderItem(
        PosOrderItem $item,
        string $mode,
        string $shortage,
        ?string $actualUnitCost = null,
    ): void {
        $fill = ['shortage_quantity' => '0.00'];

        if (in_array($mode, self::REPLENISHMENT_MODES, true)) {
            $priorAllocated = bcadd((string) $item->allocated_quantity, '0', 2);
            $fill['allocated_quantity'] = bcadd($priorAllocated, $shortage, 2);

            if ($actualUnitCost !== null) {
                $blendedUnits = bcadd($priorAllocated, $shortage, 2);

                if (bccomp($blendedUnits, '0.00', 2) > 0) {
                    $blendedCost = bcadd(
                        bcmul($priorAllocated, (string) $item->unit_cost_snapshot, 2),
                        bcmul($shortage, $actualUnitCost, 2),
                        2,
                    );
                    $fill['unit_cost_snapshot'] = BcMath::round(bcdiv($blendedCost, $blendedUnits, 4), 2);
                }
            }
        }

        if ($item->lot_reconciliation_status === PosOrderItem::LOT_PENDING_ASSIGNMENT) {
            $fill['lot_reconciliation_status'] = PosOrderItem::LOT_RESOLVED;
        }

        $item->forceFill($fill)->save();
    }
}
