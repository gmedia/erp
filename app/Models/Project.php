<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Proyek (T4C-PR1, #1073). Nomor `PRJ-YYYY-NNNN` dari DocumentSequence. Data dibatasi cabang.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int $branch_id
 * @property int|null $department_id
 * @property int|null $customer_id
 * @property int|null $sales_order_id
 * @property int|null $project_manager_id
 * @property string $project_number
 * @property string $name
 * @property string|null $description
 * @property string $billing_type
 * @property string $status
 * @property int|null $currency_id
 * @property string $contract_value
 * @property string $budget_amount
 * @property string|null $attachment_path
 * @property Carbon|null $start_date
 * @property Carbon|null $target_end_date
 * @property Carbon|null $actual_end_date
 *
 * @mixin \Eloquent
 */
class Project extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const DOCUMENT_TYPE = 'project';

    public const DOCUMENT_PREFIX = 'PRJ';

    public const BILLING_TYPES = ['fixed_price', 'time_and_material', 'milestone', 'internal'];

    public const STATUS_DRAFT = 'draft';

    public const STATUSES = [self::STATUS_DRAFT, 'active', 'on_hold', 'completed', 'cancelled'];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['branch', 'department', 'customer', 'salesOrder', 'projectManager', 'currency'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'department_id',
        'customer_id',
        'sales_order_id',
        'project_manager_id',
        'project_number',
        'name',
        'description',
        'billing_type',
        'status',
        'currency_id',
        'contract_value',
        'budget_amount',
        'start_date',
        'target_end_date',
        'actual_end_date',
        'attachment_path',
        'created_by',
        'updated_by',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function projectManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'project_manager_id');
    }

    /**
     * Perusahaan efektif proyek: kolom `company_id` (nullable pada data lama) lalu perusahaan cabangnya.
     */
    public function resolvedCompanyId(): ?int
    {
        $companyId = $this->company_id ?? Branch::query()->whereKey($this->branch_id)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    public function timesheetEntries(): HasMany
    {
        return $this->hasMany(ProjectTimesheetEntry::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['company_id', 'branch_id', 'department_id', 'customer_id', 'sales_order_id', 'project_manager_id', 'currency_id']),
            ...$this->dateCasts(['start_date', 'target_end_date', 'actual_end_date']),
            ...$this->decimalCasts(['contract_value', 'budget_amount']),
        ];
    }
}
