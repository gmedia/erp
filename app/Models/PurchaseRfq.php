<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\PurchaseRfqFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Multi-supplier Request for Quotation (#2300).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int|null $purchase_request_id
 * @property string $number
 * @property string $title
 * @property string $currency_code
 * @property Carbon $due_date
 * @property string $status
 * @property int|null $awarded_supplier_id
 * @property int|null $awarded_purchase_order_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $sent_at
 * @property Carbon|null $awarded_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Branch|null $branch
 * @property-read PurchaseRequest|null $purchaseRequest
 * @property-read Supplier|null $awardedSupplier
 * @property-read PurchaseOrder|null $awardedPurchaseOrder
 * @property-read User|null $creator
 * @property-read User|null $updater
 * @property-read Collection<int, PurchaseRfqItem> $items
 * @property-read Collection<int, PurchaseRfqSupplier> $suppliers
 * @property-read Collection<int, PurchaseRfqQuote> $quotes
 *
 * @method static \Database\Factories\PurchaseRfqFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfq newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfq newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfq query()
 *
 * @mixin \Eloquent
 */
class PurchaseRfq extends Model
{
    /** @use HasFactory<PurchaseRfqFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_EVALUATING = 'evaluating';

    public const STATUS_AWARDED = 'awarded';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SENT,
        self::STATUS_EVALUATING,
        self::STATUS_AWARDED,
        self::STATUS_CANCELLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'purchase_request_id',
        'number',
        'title',
        'currency_code',
        'due_date',
        'status',
        'awarded_supplier_id',
        'awarded_purchase_order_id',
        'notes',
        'created_by',
        'updated_by',
        'sent_at',
        'awarded_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function awardedSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'awarded_supplier_id');
    }

    public function awardedPurchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'awarded_purchase_order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRfqItem::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(PurchaseRfqSupplier::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseRfqQuote::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'sent_at' => 'datetime',
            'awarded_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Entitas baru hanya dilayani lewat ULID (tanpa fallback id numerik).
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
