<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\SalesOrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Pesanan penjualan (blueprint §3.2 #3). Kolom publik `ulid` dipakai sebagai route key.
 *
 * @property int $id
 * @property string $ulid
 * @property string $order_number
 * @property int|null $sales_quotation_id
 * @property int $customer_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $default_warehouse_id
 * @property int|null $department_id
 * @property Carbon $order_date
 * @property Carbon|null $expected_delivery_date
 * @property string $billing_mode
 * @property string $currency
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $billed_amount
 * @property string $exchange_rate
 * @property string|null $base_subtotal
 * @property string|null $base_tax_amount
 * @property string|null $base_grand_total
 * @property string $status
 * @property bool $credit_override_approved
 * @property string|null $payment_terms
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Customer $customer
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read Warehouse|null $defaultWarehouse
 * @property-read Department|null $department
 * @property-read SalesQuotation|null $salesQuotation
 * @property-read User|null $creator
 * @property-read User|null $confirmer
 * @property-read Collection<int, SalesOrderItem> $items
 * @property-read Collection<int, SalesOrderBillingMilestone> $billingMilestones
 * @property-read Collection<int, StockReservation> $stockReservations
 *
 * @method static Builder<static>|SalesOrder newModelQuery()
 * @method static Builder<static>|SalesOrder newQuery()
 * @method static Builder<static>|SalesOrder query()
 *
 * @mixin \Eloquent
 */
class SalesOrder extends Model
{
    /** @use HasFactory<SalesOrderFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_PARTIALLY_DELIVERED = 'partially_delivered';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_PARTIALLY_BILLED = 'partially_billed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const BILLING_MODE_STANDARD = 'standard';

    public const BILLING_MODE_MILESTONE = 'milestone';

    /**
     * Status yang masih memberi eksposur piutang (belum tertagih penuh dan belum dibatalkan).
     *
     * @var list<string>
     */
    public const OPEN_EXPOSURE_STATUSES = [
        self::STATUS_CONFIRMED,
        self::STATUS_PARTIALLY_DELIVERED,
        self::STATUS_DELIVERED,
        self::STATUS_PARTIALLY_BILLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'order_number',
        'sales_quotation_id',
        'customer_id',
        'branch_id',
        'company_id',
        'default_warehouse_id',
        'department_id',
        'order_date',
        'expected_delivery_date',
        'billing_mode',
        'currency',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'exchange_rate',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'billed_amount',
        'status',
        'credit_override_approved',
        'payment_terms',
        'notes',
        'created_by',
        'confirmed_by',
        'confirmed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sales_quotation_id' => 'integer',
        'customer_id' => 'integer',
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'default_warehouse_id' => 'integer',
        'department_id' => 'integer',
        'order_date' => 'date',
        'expected_delivery_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'billed_amount' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'base_subtotal' => 'decimal:2',
        'base_tax_amount' => 'decimal:2',
        'base_grand_total' => 'decimal:2',
        'credit_override_approved' => 'boolean',
        'created_by' => 'integer',
        'confirmed_by' => 'integer',
        'confirmed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<SalesQuotation, $this>
     */
    public function salesQuotation(): BelongsTo
    {
        return $this->belongsTo(SalesQuotation::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function defaultWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * @return HasMany<SalesOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasMany<SalesOrderBillingMilestone, $this>
     */
    public function billingMilestones(): HasMany
    {
        return $this->hasMany(SalesOrderBillingMilestone::class)->orderBy('sequence');
    }

    /**
     * @return HasMany<StockReservation, $this>
     */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    /**
     * @return MorphMany<TaxDocumentLine, $this>
     */
    public function taxDocumentLines(): MorphMany
    {
        return $this->morphMany(TaxDocumentLine::class, 'taxable');
    }
}
