<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\RecurringJournalFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $name
 * @property string|null $description
 * @property string|null $reference_template
 * @property int|null $fiscal_year_id
 * @property string $frequency
 * @property Carbon $next_run_date
 * @property Carbon|null $last_run_date
 * @property Carbon|null $end_date
 * @property numeric $total_amount
 * @property bool $auto_post
 * @property bool $is_active
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 * @property-read FiscalYear|null $fiscalYear
 * @property-read Collection<int, JournalEntry> $generatedEntries
 * @property-read int|null $generated_entries_count
 * @property-read Collection<int, RecurringJournalLine> $lines
 * @property-read int|null $lines_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal active()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal due()
 * @method static \Database\Factories\RecurringJournalFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereAutoPost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereFiscalYearId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereFrequency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereLastRunDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereNextRunDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereTotalAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringJournal whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class RecurringJournal extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    /** @use HasFactory<RecurringJournalFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'reference_template',
        'fiscal_year_id',
        'frequency',
        'next_run_date',
        'last_run_date',
        'end_date',
        'total_amount',
        'auto_post',
        'is_active',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'next_run_date' => 'date',
        'last_run_date' => 'date',
        'end_date' => 'date',
        'total_amount' => 'decimal:2',
        'auto_post' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RecurringJournalLine::class);
    }

    public function generatedEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class, 'source_id')
            ->where('source_type', self::class);
    }

    /**
     * Check if the journal template is balanced (total debit = total credit)
     */
    public function isBalanced(): bool
    {
        $totalDebit = $this->lines->sum('debit');
        $totalCredit = $this->lines->sum('credit');

        return bccomp((string) $totalDebit, (string) $totalCredit, 2) === 0;
    }

    /**
     * Scope to get only active recurring journals
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to get recurring journals that are due for execution
     */
    public function scopeDue($query)
    {
        return $query->where('is_active', true)
            ->where('next_run_date', '<=', now()->toDateString())
            ->where(function ($q) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', now()->toDateString());
            });
    }
}
