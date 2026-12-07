<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Anggota tim proyek dengan tarif biaya & tagih per jam (T4C-PR1, #1073).
 *
 * @property int $id
 * @property string $ulid
 * @property int $project_id
 * @property int $employee_id
 * @property string $role
 * @property string $hourly_cost_rate
 * @property string $hourly_bill_rate
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class ProjectMember extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'employee_id',
        'role',
        'hourly_cost_rate',
        'hourly_bill_rate',
        'is_active',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['project_id', 'employee_id']),
            ...$this->booleanCasts(['is_active']),
            ...$this->decimalCasts(['hourly_cost_rate', 'hourly_bill_rate']),
        ];
    }
}
