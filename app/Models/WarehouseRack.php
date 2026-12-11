<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rak gudang (T5C1-PR1, #1309): selalu berada di dalam satu zona dan satu gudang yang sama.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property int $warehouse_zone_id
 * @property string $code
 * @property string $name
 * @property string|null $aisle
 * @property string|null $max_weight_kg
 * @property bool $is_active
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 * @property-read WarehouseZone $zone
 */
class WarehouseRack extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_id',
        'warehouse_zone_id',
        'code',
        'name',
        'aisle',
        'max_weight_kg',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'warehouse_zone_id' => 'integer',
        'max_weight_kg' => 'decimal:2',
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
     * @return HasMany<WarehouseBin, $this>
     */
    public function bins(): HasMany
    {
        return $this->hasMany(WarehouseBin::class);
    }
}
