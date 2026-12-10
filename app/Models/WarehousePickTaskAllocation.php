<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Alokasi per pesanan untuk tugas picking batch (T5C1-PR5, #1318).
 *
 * `allocated_qty` = porsi kuantitas tugas yang menjadi milik satu baris `DeliveryOrderItem`.
 * Setelah picking, hasil disortir ke `target_staging_bin_id` dan dikonfirmasi lewat
 * `POST /api/warehouse-pick-waves/{warehousePickWave}/confirm-sortation`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_pick_task_id
 * @property int|null $delivery_order_id
 * @property int|null $delivery_order_item_id
 * @property int|null $target_staging_bin_id
 * @property string $allocated_qty
 * @property string $sorted_qty
 * @property string $status
 * @property int|null $sorted_by_user_id
 * @property Carbon|null $sorted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WarehousePickTask $task
 * @property-read DeliveryOrder|null $deliveryOrder
 * @property-read DeliveryOrderItem|null $deliveryOrderItem
 * @property-read WarehouseBin|null $targetStagingBin
 * @property-read User|null $sortedBy
 */
class WarehousePickTaskAllocation extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SORTED = 'sorted';

    public const STATUS_SHORT = 'short';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_pick_task_id',
        'delivery_order_id',
        'delivery_order_item_id',
        'target_staging_bin_id',
        'allocated_qty',
        'sorted_qty',
        'status',
        'sorted_by_user_id',
        'sorted_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_pick_task_id' => 'integer',
        'delivery_order_id' => 'integer',
        'delivery_order_item_id' => 'integer',
        'target_staging_bin_id' => 'integer',
        'allocated_qty' => 'decimal:4',
        'sorted_qty' => 'decimal:4',
        'sorted_by_user_id' => 'integer',
        'sorted_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WarehousePickTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(WarehousePickTask::class, 'warehouse_pick_task_id');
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
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function targetStagingBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'target_staging_bin_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sortedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sorted_by_user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
