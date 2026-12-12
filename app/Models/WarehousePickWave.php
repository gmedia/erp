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
 * Gelombang picking lintas beberapa `DeliveryOrder` (T5C1-PR4, #1317).
 *
 * Kolom publik `ulid` = route key; `id` numerik tetap untuk FK dan payload.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $warehouse_id
 * @property string $wave_number
 * @property string $status
 * @property string $picking_mode
 * @property int|null $staging_bin_id
 * @property int $created_by_user_id
 * @property int|null $released_by_user_id
 * @property Carbon|null $released_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Warehouse $warehouse
 * @property-read WarehouseBin|null $stagingBin
 * @property-read User $creator
 * @property-read User|null $releaser
 * @property-read Collection<int, WarehousePickTask> $tasks
 */
class WarehousePickWave extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_RELEASED = 'released';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const ACTIVE_STATUSES = [self::STATUS_DRAFT, self::STATUS_RELEASED, self::STATUS_IN_PROGRESS];

    public const PICKING_MODE_WAVE = 'wave';

    public const PICKING_MODE_BATCH = 'batch';

    /** @var list<string> */
    public const PICKING_MODES = [self::PICKING_MODE_WAVE, self::PICKING_MODE_BATCH];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'warehouse_id',
        'wave_number',
        'status',
        'picking_mode',
        'staging_bin_id',
        'created_by_user_id',
        'released_by_user_id',
        'released_at',
        'completed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'staging_bin_id' => 'integer',
        'created_by_user_id' => 'integer',
        'released_by_user_id' => 'integer',
        'released_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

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
    public function stagingBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'staging_bin_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_user_id');
    }

    /**
     * @return HasMany<WarehousePickTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(WarehousePickTask::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }
}
