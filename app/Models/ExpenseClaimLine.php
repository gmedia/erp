<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris klaim beban (T3B-PR2, #1049). Tidak punya ULID: hanya diakses lewat dokumen induknya.
 *
 * @property int $id
 * @property int $expense_claim_id
 * @property int $expense_category_id
 * @property int|null $department_id
 * @property int|null $project_id
 * @property int|null $project_task_id
 * @property Carbon $expense_date
 * @property string $description
 * @property string $amount
 * @property string $base_amount
 * @property string|null $receipt_path
 *
 * @mixin \Eloquent
 */
class ExpenseClaimLine extends Model
{
    use BuildsAttributeCasts, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expense_claim_id',
        'expense_category_id',
        'department_id',
        'project_id',
        'project_task_id',
        'expense_date',
        'description',
        'amount',
        'base_amount',
        'receipt_path',
    ];

    /**
     * @return BelongsTo<ExpenseClaim, $this>
     */
    public function expenseClaim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class);
    }

    /**
     * @return BelongsTo<ExpenseCategory, $this>
     */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<ProjectTask, $this>
     */
    public function projectTask(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['expense_claim_id', 'expense_category_id', 'department_id', 'project_id', 'project_task_id']),
            ...$this->dateCasts(['expense_date']),
            ...$this->decimalCasts(['amount', 'base_amount']),
        ];
    }
}
