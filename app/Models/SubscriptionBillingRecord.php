<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\SubscriptionBillingRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int|null $customer_invoice_id
 * @property string|null $idempotency_key
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property numeric|null $prorated_amount
 * @property string|null $error_message
 * @property Carbon|null $billed_at
 * @property int $customer_subscription_id
 * @property Carbon $billing_period_start
 * @property Carbon $billing_period_end
 * @property numeric $amount
 * @property numeric $tax_amount
 * @property numeric $discount_amount
 * @property numeric $total
 * @property string $status
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustomerSubscription $customerSubscription
 * @property-read CustomerInvoice|null $customerInvoice
 *
 * @method static \Database\Factories\SubscriptionBillingRecordFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord overdue()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord paid()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord pending()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereBillingPeriodEnd($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereBillingPeriodStart($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereCustomerSubscriptionId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereDiscountAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord wherePaidAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereTaxAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SubscriptionBillingRecord whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SubscriptionBillingRecord extends Model
{
    /** @use HasFactory<SubscriptionBillingRecordFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'customer_invoice_id',
        'idempotency_key',
        'period_start',
        'period_end',
        'prorated_amount',
        'error_message',
        'billed_at',
        'customer_subscription_id',
        'billing_period_start',
        'billing_period_end',
        'amount',
        'tax_amount',
        'discount_amount',
        'total',
        'status',
        'paid_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'billing_period_start' => 'date',
        'billing_period_end' => 'date',
        'paid_at' => 'datetime',
        'period_start' => 'date',
        'period_end' => 'date',
        'prorated_amount' => 'decimal:2',
        'billed_at' => 'datetime',
    ];

    public function customerSubscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function revenueSchedules(): HasMany
    {
        return $this->hasMany(SubscriptionRevenueSchedule::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }

    public function scopeOverdue($query)
    {
        return $query->where('status', 'overdue');
    }
}
