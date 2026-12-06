<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Penawaran penjualan (blueprint §3.2 #2). Kolom publik `ulid` dipakai sebagai route key.
 *
 * @property int $id
 * @property string $ulid
 * @property string $quotation_number
 * @property int $customer_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $department_id
 * @property int|null $crm_opportunity_id
 * @property Carbon $quotation_date
 * @property Carbon|null $valid_until
 * @property string $currency
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $exchange_rate
 * @property string|null $base_subtotal
 * @property string|null $base_tax_amount
 * @property string|null $base_grand_total
 * @property string $status
 * @property string|null $payment_terms
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Customer $customer
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read Department|null $department
 * @property-read CrmOpportunity|null $crmOpportunity
 * @property-read User|null $creator
 * @property-read Collection<int, SalesQuotationItem> $items
 *
 * @method static Builder<static>|SalesQuotation newModelQuery()
 * @method static Builder<static>|SalesQuotation newQuery()
 * @method static Builder<static>|SalesQuotation query()
 *
 * @mixin \Eloquent
 */
class SalesQuotation extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SENT = 'sent';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CONVERTED = 'converted';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'quotation_number',
        'customer_id',
        'branch_id',
        'company_id',
        'department_id',
        'crm_opportunity_id',
        'quotation_date',
        'valid_until',
        'currency',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'exchange_rate',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'status',
        'payment_terms',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'customer_id' => 'integer',
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'department_id' => 'integer',
        'crm_opportunity_id' => 'integer',
        'quotation_date' => 'date',
        'valid_until' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'base_subtotal' => 'decimal:2',
        'base_tax_amount' => 'decimal:2',
        'base_grand_total' => 'decimal:2',
        'created_by' => 'integer',
    ];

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
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Peluang CRM asal penawaran. Null untuk penawaran standalone.
     *
     * @return BelongsTo<CrmOpportunity, $this>
     */
    public function crmOpportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'crm_opportunity_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<SalesQuotationItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalesQuotationItem::class)->orderBy('sort_order')->orderBy('id');
    }
}
