<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\BudgetFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $fiscal_year_id
 * @property string $name
 * @property string|null $description
 * @property string $budget_type
 * @property string $status
 * @property int|null $revision_number
 * @property numeric $total_amount
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $approver
 * @property-read User $creator
 * @property-read FiscalYear $fiscalYear
 * @property-read Collection<int, BudgetLine> $lines
 * @property-read int|null $lines_count
 * @property-read Collection<int, BudgetRevision> $revisions
 * @property-read Collection<int, BudgetThresholdAlert> $thresholdAlerts
 *
 * @method static \Database\Factories\BudgetFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Budget newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Budget newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Budget query()
 *
 * @mixin \Eloquent
 */
class Budget extends Model
{
    /** @use HasFactory<BudgetFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'fiscal_year_id',
        'name',
        'description',
        'budget_type',
        'status',
        'revision_number',
        'total_amount',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'revision_number' => 'integer',
        'total_amount' => 'decimal:2',
        'approved_at' => 'datetime',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(BudgetRevision::class);
    }

    public function thresholdAlerts(): HasMany
    {
        return $this->hasMany(BudgetThresholdAlert::class);
    }
}
