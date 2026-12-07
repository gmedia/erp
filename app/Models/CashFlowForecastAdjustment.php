<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Penyesuaian manual proyeksi arus kas (T3B-PR3, #1047).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $branch_id
 * @property int|null $company_id
 * @property string $scenario
 * @property string $direction
 * @property string $category
 * @property Carbon $expected_date
 * @property string $currency
 * @property string $amount
 * @property string $description
 * @property bool $is_active
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class CashFlowForecastAdjustment extends Model
{
    use HasPublicUlid;

    public const SCENARIO_BASE = 'base';

    public const SCENARIO_OPTIMISTIC = 'optimistic';

    public const SCENARIO_PESSIMISTIC = 'pessimistic';

    public const SCENARIOS = [
        self::SCENARIO_BASE,
        self::SCENARIO_OPTIMISTIC,
        self::SCENARIO_PESSIMISTIC,
    ];

    public const DIRECTION_INFLOW = 'inflow';

    public const DIRECTION_OUTFLOW = 'outflow';

    public const DIRECTIONS = [
        self::DIRECTION_INFLOW,
        self::DIRECTION_OUTFLOW,
    ];

    public const CATEGORIES = [
        'capex',
        'tax_installment',
        'loan_repayment',
        'dividend',
        'financing',
        'other',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'branch_id',
        'company_id',
        'scenario',
        'direction',
        'category',
        'expected_date',
        'currency',
        'amount',
        'description',
        'is_active',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'created_by' => 'integer',
        'expected_date' => 'date',
        'amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
