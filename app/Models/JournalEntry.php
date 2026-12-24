<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasDocumentAttachment;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\JournalEntryFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $book_code
 * @property int $fiscal_year_id
 * @property string $entry_number
 * @property Carbon $entry_date
 * @property string|null $reference
 * @property string $description
 * @property string|null $attachment_path
 * @property string|null $attachment_original_name
 * @property string $status
 * @property string $journal_type
 * @property int|null $branch_id
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read FiscalYear $fiscalYear
 * @property-read Branch|null $branch
 * @property-read float $total_credit
 * @property-read float $total_debit
 * @property-read Collection<int, JournalEntryLine> $lines
 * @property-read int|null $lines_count
 * @property-read User|null $postedBy
 * @property-read Model|Eloquent|null $source
 * @property-read JournalEntry|null $reversal
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry draft()
 * @method static \Database\Factories\JournalEntryFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry posted()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereEntryDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereEntryNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereFiscalYearId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereJournalType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry wherePostedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry wherePostedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereSourceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereSourceType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|JournalEntry whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use AssignsCompanyId, HasDocumentAttachment, HasFactory, HasPublicUlid;

    use LogsFinancialActivity;

    public const ATTACHMENT_PURPOSE = 'journal_entry_attachment';

    /** Tipe jurnal yang ditulis pengguna, bukan dibuat modul lain. */
    public const MANUAL_JOURNAL_TYPES = ['general', 'adjusting'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => 'STATUTORY',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'book_code',
        'fiscal_year_id',
        'entry_number',
        'entry_date',
        'reference',
        'description',
        'status',
        'journal_type',
        'branch_id',
        'source_type',
        'source_id',
        'created_by',
        'posted_by',
        'posted_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'entry_date' => 'date',
        'posted_at' => 'datetime',
    ];

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Jurnal pembalik dari jurnal ini: jurnal yang `source_type`/`source_id`-nya menunjuk ke sini.
     *
     * @return MorphOne<self, $this>
     */
    public function reversal(): MorphOne
    {
        return $this->morphOne(self::class, 'source');
    }

    public function isReversal(): bool
    {
        return $this->source_type === $this->getMorphClass();
    }

    /**
     * Jurnal penyusutan aset bertipe `general` tanpa `source_type`, jadi hanya dikenali dari run penyusutannya.
     */
    public function isManual(): bool
    {
        return blank($this->source_type)
            && in_array($this->journal_type, self::MANUAL_JOURNAL_TYPES, true)
            && ! AssetDepreciationRun::query()->where('journal_entry_id', $this->id)->exists();
    }

    public function isReversible(): bool
    {
        return $this->status === 'posted' && $this->isManual() && $this->reversal === null;
    }

    /**
     * Check if journal entry is balanced (Total Debit = Total Credit)
     */
    public function isBalanced(): bool
    {
        $totalDebit = $this->lines->sum('debit');
        $totalCredit = $this->lines->sum('credit');

        return bccomp((string) $totalDebit, (string) $totalCredit, 2) === 0;
    }

    /**
     * Get total debit amount
     */
    public function getTotalDebitAttribute(): float
    {
        return (float) $this->lines->sum('debit');
    }

    /**
     * Get total credit amount
     */
    public function getTotalCreditAttribute(): float
    {
        return (float) $this->lines->sum('credit');
    }

    /**
     * Scope for posted entries only
     */
    public function scopePosted($query)
    {
        return $query->where('status', 'posted');
    }

    /**
     * Scope for draft entries only
     */
    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }
}
