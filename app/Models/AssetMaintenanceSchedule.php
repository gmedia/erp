<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AssetMaintenanceScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Preventive maintenance schedule definition that generates AssetMaintenance records (#2293).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $asset_id
 * @property string $title
 * @property string $maintenance_type
 * @property string $frequency
 * @property int|null $interval_days
 * @property Carbon $next_due_date
 * @property Carbon|null $last_generated_for_date
 * @property numeric|null $estimated_cost
 * @property int|null $assigned_to_employee_id
 * @property string|null $notes
 * @property bool $is_active
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Asset|null $asset
 * @property-read Employee|null $assignedToEmployee
 * @property-read User|null $createdBy
 */
class AssetMaintenanceSchedule extends Model
{
    /** @use HasFactory<AssetMaintenanceScheduleFactory> */
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    /** @var list<string> */
    public const MAINTENANCE_TYPES = ['preventive', 'corrective', 'calibration', 'other'];

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_SEMI_ANNUAL = 'semi_annual';

    public const FREQUENCY_ANNUAL = 'annual';

    public const FREQUENCY_CUSTOM_DAYS = 'custom_days';

    /** @var list<string> */
    public const FREQUENCIES = [
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
        self::FREQUENCY_QUARTERLY,
        self::FREQUENCY_SEMI_ANNUAL,
        self::FREQUENCY_ANNUAL,
        self::FREQUENCY_CUSTOM_DAYS,
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'asset_id',
        'title',
        'maintenance_type',
        'frequency',
        'interval_days',
        'next_due_date',
        'last_generated_for_date',
        'estimated_cost',
        'assigned_to_employee_id',
        'notes',
        'is_active',
        'created_by_user_id',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function assignedToEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_to_employee_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Compute the next due date from `$from`, avoiding month-end overflow (e.g. Jan 31 -> Feb 28/29).
     */
    public function computeNextDueDate(CarbonInterface $from): CarbonImmutable
    {
        $base = CarbonImmutable::parse($from->toDateString());

        return match ($this->frequency) {
            self::FREQUENCY_WEEKLY => $base->addDays(7),
            self::FREQUENCY_MONTHLY => $base->addMonthsNoOverflow(1),
            self::FREQUENCY_QUARTERLY => $base->addMonthsNoOverflow(3),
            self::FREQUENCY_SEMI_ANNUAL => $base->addMonthsNoOverflow(6),
            self::FREQUENCY_ANNUAL => $base->addYearsNoOverflow(1),
            self::FREQUENCY_CUSTOM_DAYS => $base->addDays(max(1, (int) $this->interval_days)),
            default => $base->addMonthsNoOverflow(1),
        };
    }

    protected function casts(): array
    {
        return [
            ...$this->dateCasts([
                'next_due_date',
                'last_generated_for_date',
            ]),
            ...$this->decimalCasts(['estimated_cost']),
            ...$this->booleanCasts(['is_active']),
            ...$this->integerCasts([
                'company_id',
                'branch_id',
                'asset_id',
                'interval_days',
                'assigned_to_employee_id',
                'created_by_user_id',
            ]),
        ];
    }

    /** New entity: accept ULIDs only in URLs. */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
