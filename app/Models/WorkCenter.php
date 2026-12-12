<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Master Work Center (Track 6B, T6B-PR1, #1332). Kapasitas harian dan tarif per jam disimpan sebagai
 * desimal; seluruh perhitungan biaya/kapasitas memakai BCMath (tanpa float).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property numeric $capacity_hours_per_day
 * @property int $working_days_per_week
 * @property numeric $efficiency_pct
 * @property numeric $setup_rate_per_hour
 * @property numeric $run_rate_per_hour
 * @property numeric $overhead_rate_per_hour
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Collection<int, BomRoutingOperation> $operations
 *
 * @mixin \Eloquent
 */
class WorkCenter extends Model
{
    use HasPublicUlid;

    /** Relasi yang selalu dimuat untuk respons API. */
    public const RESOURCE_RELATIONS = [
        'company:id,name',
        'branch:id,name',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'code',
        'name',
        'description',
        'capacity_hours_per_day',
        'working_days_per_week',
        'efficiency_pct',
        'setup_rate_per_hour',
        'run_rate_per_hour',
        'overhead_rate_per_hour',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'capacity_hours_per_day' => 'decimal:2',
        'efficiency_pct' => 'decimal:2',
        'setup_rate_per_hour' => 'decimal:2',
        'run_rate_per_hour' => 'decimal:2',
        'overhead_rate_per_hour' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(BomRoutingOperation::class);
    }
}
