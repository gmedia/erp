<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Surat jalan / pengiriman barang O2C (T1B-PR7, blueprint §3.2 #5). Kolom publik `ulid` = route key.
 *
 * @property int $id
 * @property string $ulid
 * @property string $delivery_number
 * @property int $sales_order_id
 * @property int $customer_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int|null $company_id
 * @property int $fiscal_year_id
 * @property Carbon $delivery_date
 * @property string|null $shipping_address
 * @property string|null $driver_name
 * @property string|null $vehicle_number
 * @property string|null $tracking_number
 * @property string $status
 * @property int|null $journal_entry_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $dispatched_by
 * @property Carbon|null $dispatched_at
 * @property-read EloquentCollection<int, DeliveryOrderItem> $items
 * @property-read Warehouse $warehouse
 * @property-read Customer $customer
 */
class DeliveryOrder extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'delivery_number',
        'sales_order_id',
        'customer_id',
        'branch_id',
        'warehouse_id',
        'company_id',
        'fiscal_year_id',
        'delivery_date',
        'shipping_address',
        'driver_name',
        'vehicle_number',
        'tracking_number',
        'status',
        'journal_entry_id',
        'notes',
        'created_by',
        'dispatched_by',
        'dispatched_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sales_order_id' => 'integer',
        'customer_id' => 'integer',
        'branch_id' => 'integer',
        'warehouse_id' => 'integer',
        'company_id' => 'integer',
        'fiscal_year_id' => 'integer',
        'journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'dispatched_by' => 'integer',
        'delivery_date' => 'date',
        'dispatched_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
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

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /**
     * @return HasMany<DeliveryOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(DeliveryOrderItem::class);
    }
}
