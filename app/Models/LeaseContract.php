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
 * Kontrak sewa PSAK 73 / IFRS 16 (T9A-PR6, #1675).
 *
 * Menyimpan parameter kontrak, akun GL, dan total awal dalam mata uang kontrak
 * serta mata uang fungsional (PSAK 10: liabilitas moneter vs ROU non-moneter).
 * URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $contract_number
 * @property int|null $lessor_supplier_id
 * @property string $asset_description
 * @property string $currency_code
 * @property string $exchange_rate
 * @property Carbon $commencement_date
 * @property Carbon $end_date
 * @property int $term_months
 * @property string $payment_timing
 * @property string $monthly_payment_amount
 * @property string $annual_ibr_percent
 * @property string $initial_direct_cost
 * @property string $restoration_provision
 * @property string $residual_guarantee
 * @property bool $is_short_term_exempt
 * @property bool $is_low_value_exempt
 * @property string $tax_book_treatment
 * @property string $initial_liability_amount
 * @property string $initial_rou_amount
 * @property string $initial_liability_functional
 * @property string $initial_rou_functional
 * @property int|null $rou_account_id
 * @property int|null $accum_depr_account_id
 * @property int|null $liability_account_id
 * @property int|null $interest_expense_account_id
 * @property int|null $depreciation_expense_account_id
 * @property int|null $rent_clearing_account_id
 * @property int|null $restoration_provision_account_id
 * @property int|null $fiscal_rent_expense_account_id
 * @property string $status
 * @property int $version
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Supplier|null $lessor
 * @property-read Account|null $rouAccount
 * @property-read Account|null $accumDeprAccount
 * @property-read Account|null $liabilityAccount
 * @property-read Account|null $interestExpenseAccount
 * @property-read Account|null $depreciationExpenseAccount
 * @property-read Account|null $rentClearingAccount
 * @property-read Account|null $restorationProvisionAccount
 * @property-read Account|null $fiscalRentExpenseAccount
 * @property-read Collection<int, LeaseSchedule> $schedules
 * @property-read Collection<int, LeaseScheduleJournal> $scheduleJournals
 *
 * @mixin \Eloquent
 */
class LeaseContract extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_MODIFIED = 'modified';

    public const STATUS_TERMINATED = 'terminated';

    public const STATUS_COMPLETED = 'completed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_MODIFIED,
        self::STATUS_TERMINATED,
        self::STATUS_COMPLETED,
    ];

    public const TIMING_ARREARS = 'arrears';

    public const TIMING_ADVANCE = 'advance';

    /**
     * @var list<string>
     */
    public const PAYMENT_TIMINGS = [
        self::TIMING_ARREARS,
        self::TIMING_ADVANCE,
    ];

    public const TAX_TREATMENT_OPERATING_STRAIGHT_LINE = 'operating_straight_line';

    public const TAX_TREATMENT_SAME_AS_STATUTORY = 'same_as_statutory';

    /**
     * @var list<string>
     */
    public const TAX_BOOK_TREATMENTS = [
        self::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        self::TAX_TREATMENT_SAME_AS_STATUTORY,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'contract_number',
        'lessor_supplier_id',
        'asset_description',
        'currency_code',
        'exchange_rate',
        'commencement_date',
        'end_date',
        'term_months',
        'payment_timing',
        'monthly_payment_amount',
        'annual_ibr_percent',
        'initial_direct_cost',
        'restoration_provision',
        'residual_guarantee',
        'is_short_term_exempt',
        'is_low_value_exempt',
        'tax_book_treatment',
        'initial_liability_amount',
        'initial_rou_amount',
        'initial_liability_functional',
        'initial_rou_functional',
        'rou_account_id',
        'accum_depr_account_id',
        'liability_account_id',
        'interest_expense_account_id',
        'depreciation_expense_account_id',
        'rent_clearing_account_id',
        'restoration_provision_account_id',
        'fiscal_rent_expense_account_id',
        'status',
        'version',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency_code' => 'IDR',
        'exchange_rate' => '1.000000',
        'payment_timing' => self::TIMING_ARREARS,
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'is_short_term_exempt' => false,
        'is_low_value_exempt' => false,
        'tax_book_treatment' => self::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        'initial_liability_amount' => '0.00',
        'initial_rou_amount' => '0.00',
        'initial_liability_functional' => '0.00',
        'initial_rou_functional' => '0.00',
        'status' => self::STATUS_DRAFT,
        'version' => 1,
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'lessor_supplier_id' => 'integer',
        'commencement_date' => 'date',
        'end_date' => 'date',
        'term_months' => 'integer',
        'exchange_rate' => 'decimal:6',
        'monthly_payment_amount' => 'decimal:2',
        'annual_ibr_percent' => 'decimal:4',
        'initial_direct_cost' => 'decimal:2',
        'restoration_provision' => 'decimal:2',
        'residual_guarantee' => 'decimal:2',
        'is_short_term_exempt' => 'boolean',
        'is_low_value_exempt' => 'boolean',
        'initial_liability_amount' => 'decimal:2',
        'initial_rou_amount' => 'decimal:2',
        'initial_liability_functional' => 'decimal:2',
        'initial_rou_functional' => 'decimal:2',
        'rou_account_id' => 'integer',
        'accum_depr_account_id' => 'integer',
        'liability_account_id' => 'integer',
        'interest_expense_account_id' => 'integer',
        'depreciation_expense_account_id' => 'integer',
        'rent_clearing_account_id' => 'integer',
        'restoration_provision_account_id' => 'integer',
        'fiscal_rent_expense_account_id' => 'integer',
        'version' => 'integer',
        'created_by' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lessor(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'lessor_supplier_id');
    }

    /**
     * @return HasMany<LeaseSchedule, $this>
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(LeaseSchedule::class);
    }

    /**
     * @return HasMany<LeaseScheduleJournal, $this>
     */
    public function scheduleJournals(): HasMany
    {
        return $this->hasMany(LeaseScheduleJournal::class);
    }

    public function rouAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'rou_account_id');
    }

    public function accumDeprAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accum_depr_account_id');
    }

    public function liabilityAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'liability_account_id');
    }

    public function interestExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'interest_expense_account_id');
    }

    public function depreciationExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'depreciation_expense_account_id');
    }

    public function rentClearingAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'rent_clearing_account_id');
    }

    public function restorationProvisionAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'restoration_provision_account_id');
    }

    public function fiscalRentExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'fiscal_rent_expense_account_id');
    }

    public function isExempt(): bool
    {
        return (bool) ($this->is_short_term_exempt || $this->is_low_value_exempt);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
