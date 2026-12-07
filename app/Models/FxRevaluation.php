<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Header revaluasi kurs periode-akhir (T2A-PR5, #1031).
 *
 * @property int $id
 * @property string $ulid
 * @property string $revaluation_number
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int|null $fiscal_year_id
 * @property Carbon $revaluation_date
 * @property Carbon|null $reverse_date
 * @property bool $auto_reverse
 * @property string $status
 * @property string $total_unrealized_gain
 * @property string $total_unrealized_loss
 * @property string $net_unrealized_fx
 * @property int|null $journal_entry_id
 * @property int|null $reversal_journal_entry_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 */
class FxRevaluation extends Model
{
    use HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'revaluation_number',
        'company_id',
        'branch_id',
        'fiscal_year_id',
        'revaluation_date',
        'reverse_date',
        'auto_reverse',
        'status',
        'total_unrealized_gain',
        'total_unrealized_loss',
        'net_unrealized_fx',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'notes',
        'created_by',
        'posted_by',
        'posted_at',
        'reversed_by',
        'reversed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'fiscal_year_id' => 'integer',
        'journal_entry_id' => 'integer',
        'reversal_journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'posted_by' => 'integer',
        'reversed_by' => 'integer',
        'revaluation_date' => 'date',
        'reverse_date' => 'date',
        'auto_reverse' => 'boolean',
        'total_unrealized_gain' => 'decimal:2',
        'total_unrealized_loss' => 'decimal:2',
        'net_unrealized_fx' => 'decimal:2',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    /**
     * @return HasMany<FxRevaluationLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(FxRevaluationLine::class)->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
