<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Zona gudang (T5C1-PR1, #1309): tingkat teratas hierarki lokasi di dalam satu gudang.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property string $code
 * @property string $name
 * @property string $zone_type
 * @property string $temperature_class
 * @property bool $is_active
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 */
class WarehouseZone extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_id',
        'code',
        'name',
        'zone_type',
        'temperature_class',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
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
     * @return HasMany<WarehouseRack, $this>
     */
    public function racks(): HasMany
    {
        return $this->hasMany(WarehouseRack::class);
    }

    /**
     * @return HasMany<WarehouseBin, $this>
     */
    public function bins(): HasMany
    {
        return $this->hasMany(WarehouseBin::class);
    }
}
