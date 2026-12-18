<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pivot jurnal multi-book untuk kontrak/jadwal sewa PSAK 73 (T9A-PR6, #1675).
 *
 * Satu kontrak atau periode dapat memiliki jurnal per `book_code` dan
 * `posting_stage` (`commencement`, `periodic_accrual`, `remeasurement`).
 *
 * @property int $id
 * @property int|null $lease_schedule_id
 * @property int $lease_contract_id
 * @property int $company_id
 * @property int $journal_entry_id
 * @property string $book_code
 * @property string $posting_stage
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read LeaseContract $contract
 * @property-read LeaseSchedule|null $schedule
 * @property-read JournalEntry $journalEntry
 *
 * @mixin \Eloquent
 */
class LeaseScheduleJournal extends Model
{
    use AssignsCompanyId;

    public const BOOK_STATUTORY = 'STATUTORY';

    public const STAGE_COMMENCEMENT = 'commencement';

    public const STAGE_PERIODIC_ACCRUAL = 'periodic_accrual';

    public const STAGE_REMEASUREMENT = 'remeasurement';

    /**
     * @var list<string>
     */
    public const POSTING_STAGES = [
        self::STAGE_COMMENCEMENT,
        self::STAGE_PERIODIC_ACCRUAL,
        self::STAGE_REMEASUREMENT,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'lease_schedule_id',
        'lease_contract_id',
        'company_id',
        'journal_entry_id',
        'book_code',
        'posting_stage',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => self::BOOK_STATUTORY,
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'lease_schedule_id' => 'integer',
        'lease_contract_id' => 'integer',
        'company_id' => 'integer',
        'journal_entry_id' => 'integer',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(LeaseContract::class, 'lease_contract_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(LeaseSchedule::class, 'lease_schedule_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
