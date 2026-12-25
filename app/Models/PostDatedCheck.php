<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\PostDatedCheckFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Dokumen subledger Giro Mundur / Post-Dated Check (T7B1-PR4, #1585).
 *
 * Siklus 3 tahap: terima/terbit (reklasifikasi AR/AP ke 11150/21170), cair (ke bank),
 * dan tolak (jurnal pembalik + pemulihan sisa dokumen). Tautan GL multi-book disimpan
 * di `post_dated_check_journals` (tidak ada FK jurnal tunggal di tabel ini).
 * URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $document_number
 * @property string $direction
 * @property string $check_number
 * @property string $issuer_bank_name
 * @property int|null $bank_account_id
 * @property int|null $customer_id
 * @property int|null $supplier_id
 * @property Carbon $issue_date
 * @property Carbon $maturity_date
 * @property Carbon|null $deposited_at
 * @property Carbon|null $cleared_date
 * @property Carbon|null $bounced_date
 * @property string|null $bounce_reason
 * @property string $currency_code
 * @property numeric $exchange_rate
 * @property numeric $amount
 * @property numeric $base_amount
 * @property string $status
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Account|null $bankAccount
 * @property-read Customer|null $customer
 * @property-read Supplier|null $supplier
 * @property-read User|null $creator
 * @property-read Collection<int, PostDatedCheckAllocation> $allocations
 * @property-read Collection<int, PostDatedCheckJournal> $journals
 *
 * @method static \Database\Factories\PostDatedCheckFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class PostDatedCheck extends Model
{
    /** @use HasFactory<PostDatedCheckFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const DIRECTION_RECEIVABLE = 'receivable';

    public const DIRECTION_PAYABLE = 'payable';

    /**
     * @var list<string>
     */
    public const DIRECTIONS = [
        self::DIRECTION_RECEIVABLE,
        self::DIRECTION_PAYABLE,
    ];

    public const STATUS_RECEIVED = 'received';

    public const STATUS_DEPOSITED = 'deposited';

    public const STATUS_CLEARED = 'cleared';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Status giro AR yang alokasinya mengurangi amount_received faktur: jurnal tahap 1
     * sudah mengkredit 11200 dan belum dibalik (bukan bounced/cancelled).
     *
     * @var list<string>
     */
    public const AR_SETTLED_STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_DEPOSITED,
        self::STATUS_CLEARED,
    ];

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_DEPOSITED,
        self::STATUS_CLEARED,
        self::STATUS_BOUNCED,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'company:id,name',
        'branch:id,name',
        'customer:id,name',
        'supplier:id,name',
        'bankAccount:id,ulid,code,name,is_cash_flow',
        'allocations.customerInvoice:id,ulid,invoice_number,invoice_date,due_date,status,amount_due,currency,exchange_rate',
        'allocations.supplierBill:id,ulid,bill_number,bill_date,due_date,status,amount_due,currency,exchange_rate',
        'journals:id,post_dated_check_id,stage,book_code,journal_entry_id,created_at',
        'journals.journalEntry:id,entry_number,entry_date,status',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'document_number',
        'direction',
        'check_number',
        'issuer_bank_name',
        'bank_account_id',
        'customer_id',
        'supplier_id',
        'issue_date',
        'maturity_date',
        'deposited_at',
        'cleared_date',
        'bounced_date',
        'bounce_reason',
        'currency_code',
        'exchange_rate',
        'amount',
        'base_amount',
        'status',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency_code' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => self::STATUS_RECEIVED,
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<PostDatedCheckAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PostDatedCheckAllocation::class);
    }

    /**
     * @return HasMany<PostDatedCheckJournal, $this>
     */
    public function journals(): HasMany
    {
        return $this->hasMany(PostDatedCheckJournal::class);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'bank_account_id' => 'integer',
            'customer_id' => 'integer',
            'supplier_id' => 'integer',
            'created_by' => 'integer',
            ...$this->dateCasts([
                'issue_date',
                'maturity_date',
                'deposited_at',
                'cleared_date',
                'bounced_date',
            ]),
            'exchange_rate' => 'decimal:6',
            ...$this->decimalCasts([
                'amount',
                'base_amount',
            ]),
        ];
    }
}
