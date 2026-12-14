<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Penilaian kinerja karyawan pada satu siklus (T6D-PR3, #1393).
 * Status: draft -> submitted -> calibrated -> finalized (terminal).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $appraisal_cycle_id
 * @property int $employee_id
 * @property int|null $reviewer_user_id
 * @property string $status
 * @property string $total_score
 * @property string|null $notes
 * @property-read AppraisalCycle|null $cycle
 * @property-read Employee|null $employee
 */
class EmployeeAppraisal extends Model
{
    use HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_CALIBRATED = 'calibrated';

    public const STATUS_FINALIZED = 'finalized';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'appraisal_cycle_id',
        'employee_id',
        'reviewer_user_id',
        'status',
        'total_score',
        'notes',
        'submitted_at',
        'calibrated_at',
        'finalized_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'total_score' => 'decimal:2',
        'submitted_at' => 'datetime',
        'calibrated_at' => 'datetime',
        'finalized_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AppraisalCycle::class, 'appraisal_cycle_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    /**
     * @return HasMany<AppraisalScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(AppraisalScore::class);
    }
}
