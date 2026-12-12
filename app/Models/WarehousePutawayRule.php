<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Aturan directed putaway data-driven (T5C1-PR2, #1310).
 *
 * Urutan evaluasi: `priority` terkecil lebih dulu, lalu `id`. Aturan tanpa `product_id` dan
 * tanpa `product_category_id` berlaku sebagai fallback untuk semua produk di gudang tersebut.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property string $name
 * @property int $priority
 * @property int|null $product_category_id
 * @property int|null $product_id
 * @property string|null $required_temperature_class
 * @property int|null $target_zone_id
 * @property string $target_bin_type
 * @property bool $prefer_same_product_bin
 * @property bool $prefer_same_lot_bin
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 * @property-read ProductCategory|null $productCategory
 * @property-read Product|null $product
 * @property-read WarehouseZone|null $targetZone
 */
class WarehousePutawayRule extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_id',
        'name',
        'priority',
        'product_category_id',
        'product_id',
        'required_temperature_class',
        'target_zone_id',
        'target_bin_type',
        'prefer_same_product_bin',
        'prefer_same_lot_bin',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'priority' => 'integer',
        'product_category_id' => 'integer',
        'product_id' => 'integer',
        'target_zone_id' => 'integer',
        'prefer_same_product_bin' => 'boolean',
        'prefer_same_lot_bin' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function productCategory(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<WarehouseZone, $this>
     */
    public function targetZone(): BelongsTo
    {
        return $this->belongsTo(WarehouseZone::class, 'target_zone_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForWarehouse(Builder $query, int $warehouseId): Builder
    {
        return $query->where('warehouse_id', $warehouseId);
    }
}
