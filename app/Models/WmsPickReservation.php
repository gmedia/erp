<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pre-reservasi stok picking WMS per bin/lot (Track 7C PR1, #1578).
 *
 * Dibuat saat wave picking dirilis dan dikonsumsi/dilepas saat tugas dipicking atau wave
 * dibatalkan. Menahan kuantitas agar ATP dan pemindaian RF offline tidak menjual stok ganda.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property int $warehouse_bin_id
 * @property int $product_id
 * @property int|null $product_lot_id
 * @property int $warehouse_pick_wave_id
 * @property int $warehouse_pick_task_id
 * @property string $reserved_qty
 * @property string $fulfilled_qty
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 * @property-read WarehouseBin $warehouseBin
 * @property-read Product $product
 * @property-read ProductLot|null $productLot
 * @property-read WarehousePickWave $wave
 * @property-read WarehousePickTask $task
 *
 * @method static Builder<static>|WmsPickReservation newModelQuery()
 * @method static Builder<static>|WmsPickReservation newQuery()
 * @method static Builder<static>|WmsPickReservation query()
 * @method static Builder<static>|WmsPickReservation active()
 *
 * @mixin \Eloquent
 */
class WmsPickReservation extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUS_RELEASED = 'released';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_FULFILLED,
        self::STATUS_RELEASED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'warehouse_id',
        'warehouse_bin_id',
        'product_id',
        'product_lot_id',
        'warehouse_pick_wave_id',
        'warehouse_pick_task_id',
        'reserved_qty',
        'fulfilled_qty',
        'status',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'warehouse_bin_id' => 'integer',
        'product_id' => 'integer',
        'product_lot_id' => 'integer',
        'warehouse_pick_wave_id' => 'integer',
        'warehouse_pick_task_id' => 'integer',
        'reserved_qty' => 'decimal:4',
        'fulfilled_qty' => 'decimal:4',
    ];

    /**
     * Sisa kuantitas yang belum dikonsumsi (bcmath skala 4, tidak pernah negatif).
     */
    public function remainingQty(): string
    {
        $remaining = bcsub((string) $this->reserved_qty, (string) $this->fulfilled_qty, 4);

        return bccomp($remaining, '0', 4) > 0 ? $remaining : '0.0000';
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function warehouseBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class);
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
    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    /**
     * @return BelongsTo<WarehousePickWave, $this>
     */
    public function wave(): BelongsTo
    {
        return $this->belongsTo(WarehousePickWave::class, 'warehouse_pick_wave_id');
    }

    /**
     * @return BelongsTo<WarehousePickTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(WarehousePickTask::class, 'warehouse_pick_task_id');
    }
}
