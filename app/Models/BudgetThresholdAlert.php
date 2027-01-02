<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Peringatan ambang anggaran 80% / 90% / 100% (#2357). Idempoten lewat
 * `idempotency_key` unik per perusahaan/budget/baris/ambang/periode.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $budget_id
 * @property int|null $budget_line_id
 * @property int $threshold_percent
 * @property string $period_key
 * @property string $idempotency_key
 * @property string $budget_amount
 * @property string $actual_amount
 * @property string $committed_amount
 * @property string $utilization_percent
 * @property string $status
 * @property Carbon $triggered_at
 * @property int|null $acknowledged_by
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Budget $budget
 * @property-read BudgetLine|null $budgetLine
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read User|null $acknowledger
 */
class BudgetThresholdAlert extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_OPEN = 'open';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ACKNOWLEDGED,
    ];

    /**
     * @var list<int>
     */
    public const THRESHOLDS = [80, 90, 100];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'budget_id',
        'budget_line_id',
        'threshold_percent',
        'period_key',
        'idempotency_key',
        'budget_amount',
        'actual_amount',
        'committed_amount',
        'utilization_percent',
        'status',
        'triggered_at',
        'acknowledged_by',
        'acknowledged_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'threshold_percent' => 'integer',
        'budget_amount' => 'decimal:2',
        'actual_amount' => 'decimal:2',
        'committed_amount' => 'decimal:2',
        'utilization_percent' => 'decimal:2',
        'triggered_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
