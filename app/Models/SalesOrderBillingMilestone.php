<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\SalesOrderBillingMilestoneFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Termin penagihan SO mode milestone (blueprint §3.2 #3). Kolom publik `ulid` dipakai sebagai route key.
 *
 * @property int $id
 * @property string $ulid
 * @property int $sales_order_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $sequence
 * @property string $name
 * @property string $percentage
 * @property string $amount
 * @property string|null $due_condition
 * @property int|null $customer_invoice_id
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesOrder $salesOrder
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read CustomerInvoice|null $customerInvoice
 *
 * @method static Builder<static>|SalesOrderBillingMilestone newModelQuery()
 * @method static Builder<static>|SalesOrderBillingMilestone newQuery()
 * @method static Builder<static>|SalesOrderBillingMilestone query()
 *
 * @mixin \Eloquent
 */
class SalesOrderBillingMilestone extends Model
{
    /** @use HasFactory<SalesOrderBillingMilestoneFactory> */
    use HasFactory, HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_INVOICED = 'invoiced';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'sales_order_id',
        'branch_id',
        'company_id',
        'sequence',
        'name',
        'percentage',
        'amount',
        'due_condition',
        'customer_invoice_id',
        'status',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sales_order_id' => 'integer',
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'sequence' => 'integer',
        'percentage' => 'decimal:2',
        'amount' => 'decimal:2',
        'customer_invoice_id' => 'integer',
    ];

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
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
     * @return BelongsTo<CustomerInvoice, $this>
     */
    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }
}
