<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bin gudang (T5C1-PR1, #1309): unit lokasi terkecil untuk putaway/picking.
 *
 * `warehouse_rack_id` nullable karena satu zona boleh memiliki bin tanpa rak (mis. area receiving).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property int $warehouse_zone_id
 * @property int|null $warehouse_rack_id
 * @property string $code
 * @property string|null $barcode
 * @property string|null $level
 * @property string|null $position
 * @property string $bin_type
 * @property string|null $max_weight_kg
 * @property string|null $max_volume_m3
 * @property string|null $max_units
 * @property int $pick_sequence
 * @property bool $is_pickable
 * @property bool $is_putaway_allowed
 * @property bool $is_active
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 * @property-read WarehouseZone $zone
 * @property-read WarehouseRack|null $rack
 */
class WarehouseBin extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_id',
        'warehouse_zone_id',
        'warehouse_rack_id',
        'code',
        'barcode',
        'level',
        'position',
        'bin_type',
        'max_weight_kg',
        'max_volume_m3',
        'max_units',
        'pick_sequence',
        'is_pickable',
        'is_putaway_allowed',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'warehouse_zone_id' => 'integer',
        'warehouse_rack_id' => 'integer',
        'max_weight_kg' => 'decimal:2',
        'max_volume_m3' => 'decimal:4',
        'max_units' => 'decimal:4',
        'pick_sequence' => 'integer',
        'is_pickable' => 'boolean',
        'is_putaway_allowed' => 'boolean',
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
     * @return BelongsTo<WarehouseZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(WarehouseZone::class, 'warehouse_zone_id');
    }

    /**
     * @return BelongsTo<WarehouseRack, $this>
     */
    public function rack(): BelongsTo
    {
        return $this->belongsTo(WarehouseRack::class, 'warehouse_rack_id');
    }

    /**
     * @return HasMany<StockMovement, $this>
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
