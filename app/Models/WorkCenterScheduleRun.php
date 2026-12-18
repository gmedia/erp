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
 * Run Finite Capacity Scheduling / CRP (T9B-PR1, #1676).
 *
 * Menyimpan hasil simulasi atau penerapan penjadwalan kapasitas terbatas untuk satu horizon.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $run_number
 * @property Carbon|null $horizon_start_date
 * @property Carbon|null $horizon_end_date
 * @property string $dispatch_rule
 * @property string $status
 * @property array<string, mixed>|null $summary_json
 * @property Carbon|null $applied_at
 * @property int|null $created_by
 * @property int|null $applied_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read User|null $creator
 * @property-read Collection<int, WorkCenterScheduledOperation> $operations
 *
 * @mixin \Eloquent
 */
class WorkCenterScheduleRun extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_SIMULATED = 'simulated';

    public const STATUS_APPLIED = 'applied';

    public const DISPATCH_RULE_EDD = 'edd';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'run_number',
        'horizon_start_date',
        'horizon_end_date',
        'dispatch_rule',
        'status',
        'summary_json',
        'applied_at',
        'created_by',
        'applied_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'horizon_start_date' => 'date',
        'horizon_end_date' => 'date',
        'summary_json' => 'array',
        'applied_at' => 'datetime',
        'created_by' => 'integer',
        'applied_by' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(WorkCenterScheduledOperation::class, 'schedule_run_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
