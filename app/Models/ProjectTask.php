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
 * Tugas WBS hierarkis dalam proyek (T4C-PR1, #1073).
 *
 * @property int $id
 * @property string $ulid
 * @property int $project_id
 * @property int|null $parent_task_id
 * @property string $code
 * @property string $name
 * @property string $status
 * @property Carbon|null $start_date
 * @property Carbon|null $due_date
 * @property string $estimated_hours
 * @property string $budget_amount
 * @property int $sort_order
 * @property string|null $description
 *
 * @mixin \Eloquent
 */
class ProjectTask extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUSES = ['todo', 'in_progress', 'completed', 'cancelled'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'parent_task_id',
        'code',
        'name',
        'description',
        'status',
        'estimated_hours',
        'budget_amount',
        'start_date',
        'due_date',
        'sort_order',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_task_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_task_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['project_id', 'parent_task_id', 'sort_order']),
            ...$this->dateCasts(['start_date', 'due_date']),
            ...$this->decimalCasts(['estimated_hours', 'budget_amount']),
        ];
    }
}
