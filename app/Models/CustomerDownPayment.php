<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasCustomerRelation;
use App\Models\Concerns\HasFinancialTransactionRelations;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CustomerDownPaymentFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uang muka pelanggan: liabilitas kontrak sampai barang atau jasa diserahkan, PSAK 115 (#2096).
 *
 * `amount` selalu nilai bersih sebelum PPN; `total_amount` adalah kas yang diterima.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property int $customer_id
 * @property string|null $dp_number
 * @property Carbon $dp_date
 * @property string $payment_method
 * @property int $bank_account_id
 * @property string $currency
 * @property string $exchange_rate
 * @property string $amount
 * @property int|null $tax_group_id
 * @property int|null $tax_rule_id
 * @property string|null $rate_percent_snapshot
 * @property string|null $dpp_multiplier_snapshot
 * @property string|null $dpp_amount
 * @property string $tax_amount
 * @property string|null $tax_exchange_rate
 * @property string|null $tax_amount_idr
 * @property string $total_amount
 * @property string $base_amount
 * @property string $applied_amount
 * @property string $status
 * @property int|null $journal_entry_id
 * @property string|null $reference
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property int|null $voided_by
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read FiscalYear|null $fiscalYear
 * @property-read Customer|null $customer
 * @property-read Account|null $bankAccount
 * @property-read TaxGroup|null $taxGroup
 * @property-read TaxRule|null $taxRule
 * @property-read JournalEntry|null $journalEntry
 * @property-read User|null $creator
 * @property-read User|null $confirmer
 * @property-read User|null $voider
 * @property-read Collection<int, CustomerDownPaymentAllocation> $allocations
 *
 * @method static \Database\Factories\CustomerDownPaymentFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CustomerDownPayment extends Model
{
    /** @use HasFactory<CustomerDownPaymentFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasCustomerRelation, HasFactory, HasFinancialTransactionRelations, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_PARTIALLY_APPLIED = 'partially_applied';

    public const STATUS_FULLY_APPLIED = 'fully_applied';

    public const STATUS_VOID = 'void';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_CONFIRMED,
        self::STATUS_PARTIALLY_APPLIED,
        self::STATUS_FULLY_APPLIED,
        self::STATUS_VOID,
    ];

    /**
     * Sama dengan `ar_receipts.payment_method`.
     *
     * @var list<string>
     */
    public const PAYMENT_METHODS = ['bank_transfer', 'cash', 'check', 'giro', 'credit_card', 'other'];

    /**
     * Relasi yang dibaca CustomerDownPaymentResource, di daftar maupun detail.
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'customer:id,ulid,name',
        'branch:id,name',
        'fiscalYear:id,name',
        'bankAccount:id,ulid,code,name',
        'taxGroup:id,code,name',
        'journalEntry:id,ulid,entry_number',
        'creator:id,name',
        'confirmer:id,name',
        'voider:id,name',
    ];

    /**
     * Pemakaian uang muka, hanya untuk detail.
     *
     * @var list<string>
     */
    public const ALLOCATION_RELATIONS = [
        'allocations.customerInvoice:id,ulid,invoice_number',
        'allocations.journalEntry:id,ulid,entry_number',
        'allocations.reversalJournalEntry:id,ulid,entry_number',
        'allocations.creator:id,name',
        'allocations.reverser:id,name',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'fiscal_year_id',
        'customer_id',
        'dp_number',
        'dp_date',
        'payment_method',
        'bank_account_id',
        'currency',
        'exchange_rate',
        'amount',
        'tax_group_id',
        'tax_rule_id',
        'rate_percent_snapshot',
        'dpp_multiplier_snapshot',
        'dpp_amount',
        'tax_amount',
        'tax_exchange_rate',
        'tax_amount_idr',
        'total_amount',
        'base_amount',
        'applied_amount',
        'status',
        'journal_entry_id',
        'reference',
        'notes',
        'created_by',
        'confirmed_by',
        'confirmed_at',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tax_amount' => '0.00',
        'applied_amount' => '0.00',
        'status' => self::STATUS_DRAFT,
    ];

    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class);
    }

    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /**
     * @return HasMany<CustomerDownPaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerDownPaymentAllocation::class)->orderBy('id');
    }

    /**
     * Sisa uang muka yang belum dipakai, dalam mata uang dokumen dan termasuk PPN.
     */
    public function remainingAmount(): string
    {
        return bcsub($this->total_amount, $this->applied_amount, 2);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'branch_id',
                'fiscal_year_id',
                'customer_id',
                'bank_account_id',
                'tax_group_id',
                'tax_rule_id',
                'journal_entry_id',
                'created_by',
                'confirmed_by',
                'voided_by',
            ]),
            ...$this->dateCasts(['dp_date']),
            ...$this->datetimeCasts(['confirmed_at', 'voided_at']),
            ...$this->decimalCasts(['exchange_rate', 'tax_exchange_rate'], 6),
            ...$this->decimalCasts(['rate_percent_snapshot'], 4),
            ...$this->decimalCasts(['dpp_multiplier_snapshot'], 8),
            ...$this->decimalCasts([
                'amount',
                'dpp_amount',
                'tax_amount',
                'tax_amount_idr',
                'total_amount',
                'base_amount',
                'applied_amount',
            ]),
        ];
    }
}
