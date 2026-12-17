<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tautan jurnal GL Giro Mundur per tahap dan buku (multi-book ready, #1585).
 *
 * @property int $id
 * @property int $post_dated_check_id
 * @property string $stage
 * @property string $book_code
 * @property int $journal_entry_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PostDatedCheck $postDatedCheck
 * @property-read JournalEntry $journalEntry
 *
 * @mixin \Eloquent
 */
class PostDatedCheckJournal extends Model
{
    use BuildsAttributeCasts;

    public const STAGE_RECEIVED = 'received';

    public const STAGE_CLEARED = 'cleared';

    public const STAGE_BOUNCED = 'bounced';

    public const BOOK_STATUTORY = 'STATUTORY';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'post_dated_check_id',
        'stage',
        'book_code',
        'journal_entry_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => self::BOOK_STATUTORY,
    ];

    public function postDatedCheck(): BelongsTo
    {
        return $this->belongsTo(PostDatedCheck::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    protected function casts(): array
    {
        return [
            'post_dated_check_id' => 'integer',
            'journal_entry_id' => 'integer',
        ];
    }
}
