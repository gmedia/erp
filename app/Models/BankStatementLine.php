<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris mutasi bank hasil impor (T5B-PR8, #1300).
 *
 * `line_hash` adalah SHA-256 deterministik atas identitas baris + indeks kemunculan
 * di berkas, sehingga impor ulang file yang tumpang tindih melewati baris yang sudah ada.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $bank_reconciliation_id
 * @property int $bank_statement_import_id
 * @property int $bank_account_id
 * @property Carbon $transaction_date
 * @property Carbon|null $value_date
 * @property string|null $reference_number
 * @property string|null $description
 * @property string $debit_amount
 * @property string $credit_amount
 * @property string $net_amount
 * @property string|null $running_balance
 * @property string $line_hash
 * @property string $match_status
 * @property int|null $matched_journal_entry_line_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read BankReconciliation $bankReconciliation
 * @property-read BankStatementImport $bankStatementImport
 * @property-read Account $bankAccount
 * @property-read JournalEntryLine|null $matchedJournalEntryLine
 *
 * @mixin \Eloquent
 */
class BankStatementLine extends Model
{
    use HasPublicUlid;

    public const MATCH_STATUS_UNMATCHED = 'unmatched';

    public const MATCH_STATUS_PROPOSED = 'proposed';

    public const MATCH_STATUS_MATCHED = 'matched';

    public const MATCH_STATUS_IGNORED = 'ignored';

    /**
     * @var list<string>
     */
    public const MATCH_STATUSES = [
        self::MATCH_STATUS_UNMATCHED,
        self::MATCH_STATUS_PROPOSED,
        self::MATCH_STATUS_MATCHED,
        self::MATCH_STATUS_IGNORED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bank_reconciliation_id',
        'bank_statement_import_id',
        'bank_account_id',
        'transaction_date',
        'value_date',
        'reference_number',
        'description',
        'debit_amount',
        'credit_amount',
        'net_amount',
        'running_balance',
        'line_hash',
        'match_status',
        'matched_journal_entry_line_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'transaction_date' => 'date',
        'value_date' => 'date',
        'debit_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'running_balance' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankReconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class);
    }

    public function bankStatementImport(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    public function matchedJournalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'matched_journal_entry_line_id');
    }
}
