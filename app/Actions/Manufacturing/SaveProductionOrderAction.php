<?php

namespace App\Actions\Manufacturing;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Services\Manufacturing\ProductionOrderBomSnapshot;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Buat dan ubah perintah produksi draft (T4B-PR3a, #1084). Nomor `PRD-YYYY-000001`.
 *
 * Item diambil dari payload (manual) atau dari ledakan BOM (BCMath, snapshot waste) pada versi BOM yang
 * dipilih / versi aktif produk. Perubahan hanya untuk order `draft` yang belum diajukan; baris dikunci di
 * dalam transaksi agar pengajuan bersamaan tidak lolos.
 */
class SaveProductionOrderAction
{
    private const ORDER_FIELDS = [
        'unit_id',
        'bom_version_id',
        'source_warehouse_id',
        'target_warehouse_id',
        'department_id',
        'sales_order_id',
        'planned_start_date',
        'planned_end_date',
        'notes',
    ];

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly ProductionOrderBomSnapshot $snapshot,
        private readonly ProductionOrderGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $branchId): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($data, $branchId): ProductionOrder {
            $branch = Branch::query()->findOrFail($branchId);
            $product = Product::query()->findOrFail((int) $data['product_id']);
            $date = Carbon::parse((string) $data['planned_start_date']);
            $version = $this->resolveVersion($data, $product->id, $branch);

            $order = ProductionOrder::query()->create([
                'order_number' => $this->numbers->execute(
                    documentType: ProductionOrder::DOCUMENT_TYPE,
                    prefix: ProductionOrder::DOCUMENT_PREFIX,
                    branchId: $branchId,
                    date: $date,
                    companyId: $branch->company_id,
                    existingModel: ProductionOrder::class,
                    numberColumn: 'order_number',
                ),
                'product_id' => $product->id,
                'branch_id' => $branchId,
                'company_id' => $branch->company_id,
                'quantity' => (string) $data['quantity'],
                'unit_id' => $data['unit_id'] ?? $product->unit_id,
                'bom_version_id' => $version?->id,
                'source_warehouse_id' => $data['source_warehouse_id'] ?? null,
                'target_warehouse_id' => $data['target_warehouse_id'] ?? null,
                'department_id' => $data['department_id'] ?? null,
                'sales_order_id' => $data['sales_order_id'] ?? null,
                'planned_start_date' => $date->toDateString(),
                'planned_end_date' => $data['planned_end_date'] ?? null,
                'status' => ProductionOrder::STATUS_DRAFT,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->replaceItems($order, $this->itemsFor($data, $order, $version, requireItems: true));

            return $order->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ProductionOrder $order, array $data): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order, $data): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertEditable($locked);

            $this->assertDateRange($data, $locked);

            $quantityChanged = array_key_exists('quantity', $data) && bccomp((string) $data['quantity'], (string) $locked->quantity, 2) !== 0;
            $versionChanged = array_key_exists('bom_version_id', $data)
                && ($data['bom_version_id'] !== null ? (int) $data['bom_version_id'] : null) !== ($locked->bom_version_id !== null ? (int) $locked->bom_version_id : null);

            $locked->fill(array_intersect_key($data, array_flip(self::ORDER_FIELDS)));

            if (array_key_exists('quantity', $data)) {
                $locked->quantity = (string) $data['quantity'];
            }

            $locked->save();

            if (array_key_exists('items', $data) && is_array($data['items'])) {
                $this->replaceItems($locked, $this->manualItems($data['items'], $locked));
            } elseif (($quantityChanged || $versionChanged) && $locked->bom_version_id !== null) {
                $version = BomVersion::query()->findOrFail($locked->bom_version_id);
                $this->replaceItems($locked, $this->explodedItems($locked, $version));
            }

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Cek ulang rentang tanggal di bawah kunci baris (request memeriksanya pada snapshot sebelum lock).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function assertDateRange(array $data, ProductionOrder $locked): void
    {
        $start = array_key_exists('planned_start_date', $data) ? $data['planned_start_date'] : $locked->planned_start_date?->toDateString();
        $end = array_key_exists('planned_end_date', $data) ? $data['planned_end_date'] : $locked->planned_end_date?->toDateString();

        if (is_string($start) && is_string($end) && $end < $start) {
            throw ValidationException::withMessages([
                'planned_end_date' => [__('validation.manufacturing.production_order_date_range')],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveVersion(array $data, int $productId, Branch $branch): ?BomVersion
    {
        $headerScope = function ($query) use ($branch): void {
            $query->where(fn ($inner) => $inner->whereNull('branch_id')->orWhere('branch_id', $branch->id))
                ->when($branch->company_id !== null, fn ($inner) => $inner->where(fn ($company) => $company->whereNull('company_id')->orWhere('company_id', $branch->company_id)));
        };

        if (isset($data['bom_version_id'])) {
            return BomVersion::query()
                ->whereKey((int) $data['bom_version_id'])
                ->whereHas('header', fn ($header) => $header->where('is_active', true)->where($headerScope))
                ->firstOr(fn () => throw ValidationException::withMessages([
                    'bom_version_id' => [__('validation.manufacturing.production_order_branch_mismatch')],
                ]));
        }

        if (isset($data['items']) && is_array($data['items'])) {
            return null;
        }

        $header = BomHeader::query()
            ->where('finished_product_id', $productId)
            ->where('is_active', true)
            ->where($headerScope)
            ->orderByRaw('branch_id IS NULL')
            ->first();
        $version = $header instanceof BomHeader
            ? BomVersion::query()->where('bom_header_id', $header->id)->where('status', BomVersion::STATUS_ACTIVE)->first()
            : null;

        return $version ?? throw ApiErrorException::translated(422, 'manufacturing.production_order_no_bom', 'manufacturing.production_order_no_bom');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function itemsFor(array $data, ProductionOrder $order, ?BomVersion $version, bool $requireItems): array
    {
        if (isset($data['items']) && is_array($data['items'])) {
            return $this->manualItems($data['items'], $order);
        }

        if ($version === null) {
            return $requireItems
                ? throw ApiErrorException::translated(422, 'manufacturing.production_order_no_bom', 'manufacturing.production_order_no_bom')
                : [];
        }

        return $this->explodedItems($order, $version);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function explodedItems(ProductionOrder $order, BomVersion $version): array
    {
        return $this->snapshot->itemsFor($version, (string) $order->quantity, $order->source_warehouse_id, $order->branch_id);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function manualItems(array $items, ProductionOrder $order): array
    {
        $units = Product::query()->whereIn('id', array_column($items, 'product_id'))->pluck('unit_id', 'id');

        return array_map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'unit_id' => $item['unit_id'] ?? $units[(int) $item['product_id']] ?? null,
            'quantity_planned' => (string) $item['quantity_planned'],
            'waste_percentage' => (string) ($item['waste_percentage'] ?? '0'),
            'warehouse_id' => $item['warehouse_id'] ?? $order->source_warehouse_id,
            'product_lot_id' => $item['product_lot_id'] ?? null,
            'notes' => $item['notes'] ?? null,
        ], $items);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function replaceItems(ProductionOrder $order, array $items): void
    {
        $order->items()->delete();

        foreach ($items as $item) {
            $order->items()->create([
                ...$item,
                'quantity_used' => '0',
                'unit_cost' => '0',
                'cost' => '0',
            ]);
        }
    }
}
