<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Tugas picking per baris gelombang (T5C1-PR4, #1317).
 *
 * Satu baris memetakan satu kombinasi (DeliveryOrderItem, lot, bin sumber) ke staging.
 * `pick_sequence` mengikuti `warehouse_bins.pick_sequence` agar urutan jalan picker
 * mengikuti tata letak gudang.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_pick_wave_id
 * @property int|null $delivery_order_id
 * @property int|null $delivery_order_item_id
 * @property int $product_id
 * @property int|null $product_lot_id
 * @property int $source_bin_id
 * @property int|null $target_staging_bin_id
 * @property int $pick_sequence
 * @property string $requested_qty
 * @property string $picked_qty
 * @property string $status
 * @property int|null $picked_by_user_id
 * @property Carbon|null $picked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WarehousePickWave $wave
 * @property-read DeliveryOrder|null $deliveryOrder
 * @property-read DeliveryOrderItem|null $deliveryOrderItem
 * @property-read Product $product
 * @property-read ProductLot|null $lot
 * @property-read WarehouseBin $sourceBin
 * @property-read WarehouseBin|null $targetStagingBin
 * @property-read User|null $pickedBy
 * @property-read Collection<int, WarehousePickTaskAllocation> $allocations
 */
class WarehousePickTask extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PICKED = 'picked';

    public const STATUS_SHORT_PICKED = 'short_picked';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const OPEN_STATUSES = [self::STATUS_PENDING];

    /** @var list<string> */
    public const DONE_STATUSES = [self::STATUS_PICKED, self::STATUS_SHORT_PICKED];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_pick_wave_id',
        'delivery_order_id',
        'delivery_order_item_id',
        'product_id',
        'product_lot_id',
        'source_bin_id',
        'target_staging_bin_id',
        'pick_sequence',
        'requested_qty',
        'picked_qty',
        'status',
        'picked_by_user_id',
        'picked_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_pick_wave_id' => 'integer',
        'delivery_order_id' => 'integer',
        'delivery_order_item_id' => 'integer',
        'product_id' => 'integer',
        'product_lot_id' => 'integer',
        'source_bin_id' => 'integer',
        'target_staging_bin_id' => 'integer',
        'pick_sequence' => 'integer',
        'requested_qty' => 'decimal:4',
        'picked_qty' => 'decimal:4',
        'picked_by_user_id' => 'integer',
        'picked_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WarehousePickWave, $this>
     */
    public function wave(): BelongsTo
    {
        return $this->belongsTo(WarehousePickWave::class, 'warehouse_pick_wave_id');
    }

    /**
     * @return BelongsTo<DeliveryOrder, $this>
     */
    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    /**
     * @return BelongsTo<DeliveryOrderItem, $this>
     */
    public function deliveryOrderItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrderItem::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductLot, $this>
     */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    /**
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function sourceBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'source_bin_id');
    }

    /**
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function targetStagingBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'target_staging_bin_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pickedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picked_by_user_id');
    }

    /**
     * @return HasMany<WarehousePickTaskAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(WarehousePickTaskAllocation::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
