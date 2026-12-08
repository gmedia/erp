<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CustomerSubscriptionFactory;
use Illuminate\Database\Eloquent\Collection;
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
 * @property string|null $subscription_number
 * @property int|null $currency_id
 * @property numeric $quantity
 * @property numeric|null $unit_price
 * @property Carbon|null $paused_at
 * @property Carbon|null $cancelled_at
 * @property bool $auto_post_invoice
 * @property bool $recognize_deferred_revenue
 * @property int $customer_id
 * @property int $subscription_plan_id
 * @property Carbon $start_date
 * @property Carbon|null $end_date
 * @property Carbon $next_billing_date
 * @property string $status
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SubscriptionBillingRecord> $billingRecords
 * @property-read int|null $billing_records_count
 * @property-read Branch|null $branch
 * @property-read Customer $customer
 * @property-read SubscriptionPlan $subscriptionPlan
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription active()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription cancelled()
 * @method static \Database\Factories\CustomerSubscriptionFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription pastDue()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription trial()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereNextBillingDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereSubscriptionPlanId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerSubscription whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class CustomerSubscription extends Model
{
    /** @use HasFactory<CustomerSubscriptionFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'subscription_number',
        'currency_id',
        'quantity',
        'unit_price',
        'paused_at',
        'cancelled_at',
        'auto_post_invoice',
        'recognize_deferred_revenue',
        'customer_id',
        'subscription_plan_id',
        'start_date',
        'end_date',
        'next_billing_date',
        'status',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'next_billing_date' => 'date',
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'paused_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'auto_post_invoice' => 'boolean',
        'recognize_deferred_revenue' => 'boolean',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    public function billingRecords(): HasMany
    {
        return $this->hasMany(SubscriptionBillingRecord::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeTrial($query)
    {
        return $query->where('status', 'trial');
    }

    public function scopePastDue($query)
    {
        return $query->where('status', 'past_due');
    }

    public function scopeCancelled($query)
    {
        return $query->where('status', 'cancelled');
    }
}
