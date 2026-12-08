<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Transaksi antar perusahaan (T4D-PR4, #1093). Dokumen `IC`, diposting sebagai DUA jurnal cermin
 * (entitas sumber dan entitas target). Transfer antar cabang dalam satu perusahaan memakai
 * `1999-IBC`, BUKAN dokumen ini.
 *
 * @property int $id
 * @property string $ulid
 * @property string $transaction_number
 * @property int $source_company_id
 * @property int $target_company_id
 * @property int|null $source_branch_id
 * @property int|null $target_branch_id
 * @property string $transaction_type
 * @property Carbon $transaction_date
 * @property int $currency_id
 * @property string $exchange_rate
 * @property string $amount
 * @property int|null $source_counterpart_account_id
 * @property int|null $target_counterpart_account_id
 * @property string $status
 * @property int|null $source_journal_entry_id
 * @property int|null $target_journal_entry_id
 * @property int|null $source_reversal_journal_entry_id
 * @property int|null $target_reversal_journal_entry_id
 * @property string|null $description
 * @property string|null $reference
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property string|null $reversal_reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $sourceCompany
 * @property-read Company $targetCompany
 * @property-read Currency $currency
 *
 * @mixin \Eloquent
 */
class IntercompanyTransaction extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasPublicUlid, LogsFinancialActivity;

    public const DOCUMENT_TYPE = 'intercompany_transaction';

    public const DOCUMENT_PREFIX = 'IC';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_SALE = 'sale';

    public const TYPE_RECHARGE = 'recharge';

    public const TYPE_LOAN = 'loan';

    public const TYPE_TRANSFER = 'transfer';

    /** @var list<string> */
    public const TYPES = [self::TYPE_SALE, self::TYPE_RECHARGE, self::TYPE_LOAN, self::TYPE_TRANSFER];

    /** Jenis yang WAJIB menyertakan akun lawan (aset/kas) di kedua entitas. */
    public const COUNTERPART_REQUIRED_TYPES = [self::TYPE_LOAN, self::TYPE_TRANSFER];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = [
        'sourceCompany:id,ulid,code,name,base_currency_id',
        'targetCompany:id,ulid,code,name,base_currency_id',
        'sourceBranch:id,name,company_id',
        'targetBranch:id,name,company_id',
        'currency:id,code,name',
        'sourceCounterpartAccount:id,code,name',
        'targetCounterpartAccount:id,code,name',
        'sourceJournalEntry:id,entry_number',
        'targetJournalEntry:id,entry_number',
        'sourceReversalJournalEntry:id,entry_number',
        'targetReversalJournalEntry:id,entry_number',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'exchange_rate' => '1.000000',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'transaction_number',
        'source_company_id',
        'target_company_id',
        'source_branch_id',
        'target_branch_id',
        'transaction_type',
        'transaction_date',
        'currency_id',
        'exchange_rate',
        'amount',
        'source_counterpart_account_id',
        'target_counterpart_account_id',
        'status',
        'source_journal_entry_id',
        'target_journal_entry_id',
        'source_reversal_journal_entry_id',
        'target_reversal_journal_entry_id',
        'description',
        'reference',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'posted_by',
        'posted_at',
        'reversed_by',
        'reversed_at',
        'reversal_reason',
        'created_by',
    ];

    /**
     * Apakah ada dokumen antar perusahaan yang merujuk entitas master (perusahaan, cabang, atau akun lawan).
     * Dipakai guard hapus 422 karena FK bersifat restrictOnDelete.
     *
     * @param  'company'|'branch'|'account'  $kind
     */
    public static function referencesMaster(string $kind, int $id): bool
    {
        $columns = match ($kind) {
            'company' => ['source_company_id', 'target_company_id'],
            'branch' => ['source_branch_id', 'target_branch_id'],
            'account' => ['source_counterpart_account_id', 'target_counterpart_account_id'],
        };

        return static::query()->where(function (Builder $inner) use ($columns, $id): void {
            foreach ($columns as $column) {
                $inner->orWhere($column, $id);
            }
        })->exists();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function sourceCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'source_company_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function targetCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'target_company_id');
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function targetBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'target_branch_id');
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function sourceCounterpartAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_counterpart_account_id');
    }

    public function targetCounterpartAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_counterpart_account_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function sourceJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'source_journal_entry_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function targetJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'target_journal_entry_id');
    }

    public function sourceReversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'source_reversal_journal_entry_id');
    }

    public function targetReversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'target_reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Dokumen yang melibatkan $companyId sebagai sumber ATAU target.
     *
     * @param  Builder<IntercompanyTransaction>  $query
     * @return Builder<IntercompanyTransaction>
     */
    public function scopeInvolvingCompany(Builder $query, int $companyId): Builder
    {
        return $query->where(function (Builder $inner) use ($companyId): void {
            $inner->where('source_company_id', $companyId)->orWhere('target_company_id', $companyId);
        });
    }

    /**
     * SoD (#1093): pengaju dan pembuat dokumen tidak boleh menyetujuinya sendiri.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $ids = [];

        foreach ([$this->submitted_by, $this->created_by] as $userId) {
            if ($userId !== null) {
                $ids[] = (int) $userId;
            }
        }

        return array_values(array_unique($ids));
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'source_company_id',
                'target_company_id',
                'source_branch_id',
                'target_branch_id',
                'currency_id',
                'source_counterpart_account_id',
                'target_counterpart_account_id',
                'source_journal_entry_id',
                'target_journal_entry_id',
                'source_reversal_journal_entry_id',
                'target_reversal_journal_entry_id',
                'submitted_by',
                'approved_by',
                'posted_by',
                'reversed_by',
                'created_by',
            ]),
            ...$this->dateCasts(['transaction_date']),
            ...$this->datetimeCasts(['submitted_at', 'approved_at', 'posted_at', 'reversed_at']),
            ...$this->decimalCasts(['amount']),
            ...$this->decimalCasts(['exchange_rate'], 6),
        ];
    }
}
