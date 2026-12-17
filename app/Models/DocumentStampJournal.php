<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tautan jurnal GL e-Meterai per tahap dan buku (multi-book ready, T7B2-PR4, #1623).
 *
 * @property int $id
 * @property int $company_id
 * @property int $document_stamp_id
 * @property int $journal_entry_id
 * @property string $stage
 * @property string $book_code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DocumentStamp $documentStamp
 * @property-read JournalEntry $journalEntry
 *
 * @mixin \Eloquent
 */
class DocumentStampJournal extends Model
{
    public const STAGE_STAMPED = 'stamped';

    public const STAGE_VOID_REVERSAL = 'void_reversal';

    public const BOOK_STATUTORY = 'STATUTORY';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'document_stamp_id',
        'journal_entry_id',
        'stage',
        'book_code',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => self::BOOK_STATUTORY,
    ];

    public function documentStamp(): BelongsTo
    {
        return $this->belongsTo(DocumentStamp::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'document_stamp_id' => 'integer',
            'journal_entry_id' => 'integer',
        ];
    }
}
