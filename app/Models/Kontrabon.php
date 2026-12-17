<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\KontrabonFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Dokumen subledger Kontrabon / Tukar Faktur (T7B1-PR3, #1582).
 *
 * Murni dokumen subledger: tidak pernah memposting jurnal GL. Saat diakui, jatuh tempo
 * dokumen terkait digeser ke `agreed_due_date` dan dikembalikan saat dibatalkan.
 * URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property string $kontrabon_number
 * @property int $company_id
 * @property int $branch_id
 * @property string $type
 * @property int|null $customer_id
 * @property int|null $supplier_id
 * @property string $status
 * @property Carbon|null $receipt_date
 * @property Carbon|null $agreed_due_date
 * @property string|null $recipient_name
 * @property string|null $reference_number
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $acknowledged_by
 * @property int|null $cancelled_by
 * @property Carbon|null $submitted_at
 * @property Carbon|null $acknowledged_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Customer|null $customer
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, KontrabonItem> $items
 * @property-read int|null $items_count
 * @property-read User|null $creator
 * @property-read User|null $acknowledger
 * @property-read User|null $canceller
 *
 * @method static \Database\Factories\KontrabonFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Kontrabon extends Model
{
    /** @use HasFactory<KontrabonFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const TYPE_RECEIVABLE = 'receivable';

    public const TYPE_PAYABLE = 'payable';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_RECEIVABLE,
        self::TYPE_PAYABLE,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SUBMITTED,
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_COMPLETED,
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
        'items.customerInvoice:id,ulid,invoice_number,invoice_date,due_date,original_due_date,status,amount_due,grand_total,currency,exchange_rate',
        'items.supplierBill:id,ulid,bill_number,bill_date,due_date,original_due_date,status,amount_due,grand_total,currency,exchange_rate',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'kontrabon_number',
        'company_id',
        'branch_id',
        'type',
        'customer_id',
        'supplier_id',
        'status',
        'receipt_date',
        'agreed_due_date',
        'recipient_name',
        'reference_number',
        'notes',
        'created_by',
        'acknowledged_by',
        'cancelled_by',
        'submitted_at',
        'acknowledged_at',
        'completed_at',
        'cancelled_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<KontrabonItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(KontrabonItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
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
            'customer_id' => 'integer',
            'supplier_id' => 'integer',
            'created_by' => 'integer',
            'acknowledged_by' => 'integer',
            'cancelled_by' => 'integer',
            ...$this->dateCasts([
                'receipt_date',
                'agreed_due_date',
            ]),
            ...$this->datetimeCasts([
                'submitted_at',
                'acknowledged_at',
                'completed_at',
                'cancelled_at',
            ]),
        ];
    }
}
