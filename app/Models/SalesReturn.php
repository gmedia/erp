<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\SalesReturnFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Retur penjualan O2C (T1B-PR8, blueprint §3.2 #6). Kolom publik `ulid` = route key.
 *
 * @property int $id
 * @property string $ulid
 * @property string $return_number
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property int|null $sales_order_id
 * @property int|null $delivery_order_id
 * @property int|null $customer_invoice_id
 * @property int $customer_id
 * @property int $warehouse_id
 * @property Carbon $return_date
 * @property string $reason
 * @property string $status
 * @property string $subtotal
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $exchange_rate
 * @property string|null $base_subtotal
 * @property string|null $base_tax_amount
 * @property string|null $base_grand_total
 * @property int|null $credit_note_id
 * @property int|null $tax_invoice_id
 * @property int|null $cogs_journal_entry_id
 * @property int|null $created_by
 * @property int|null $confirmed_by
 * @property int|null $cancelled_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property-read Collection<int, SalesReturnItem> $items
 *
 * @method static \Database\Factories\SalesReturnFactory factory($count = null, $state = [])
 */
class SalesReturn extends Model
{
    /** @use HasFactory<SalesReturnFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Relasi yang dimuat sekali untuk {@see SalesReturnResource} (nol N+1).
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'customer',
        'branch',
        'warehouse',
        'salesOrder',
        'deliveryOrder',
        'customerInvoice',
        'creditNote',
        'taxInvoice',
        'items.product',
        'items.unit',
        'items.taxGroup',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'fiscal_year_id',
        'return_number',
        'sales_order_id',
        'delivery_order_id',
        'customer_invoice_id',
        'customer_id',
        'warehouse_id',
        'return_date',
        'reason',
        'status',
        'subtotal',
        'tax_amount',
        'grand_total',
        'exchange_rate',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'credit_note_id',
        'tax_invoice_id',
        'cogs_journal_entry_id',
        'notes',
        'created_by',
        'confirmed_by',
        'cancelled_by',
        'confirmed_at',
        'cancelled_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'fiscal_year_id' => 'integer',
        'sales_order_id' => 'integer',
        'delivery_order_id' => 'integer',
        'customer_invoice_id' => 'integer',
        'customer_id' => 'integer',
        'warehouse_id' => 'integer',
        'credit_note_id' => 'integer',
        'tax_invoice_id' => 'integer',
        'cogs_journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'confirmed_by' => 'integer',
        'cancelled_by' => 'integer',
        'return_date' => 'date',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'base_subtotal' => 'decimal:2',
        'base_tax_amount' => 'decimal:2',
        'base_grand_total' => 'decimal:2',
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    public function taxInvoice(): BelongsTo
    {
        return $this->belongsTo(TaxInvoice::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<SalesReturnItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class);
    }
}
