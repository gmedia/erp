<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\SubscriptionRevenueScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jadwal pengakuan pendapatan ditangguhkan langganan (T4A-PR2b, #1090).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int $subscription_billing_record_id
 * @property int $customer_subscription_id
 * @property Carbon $recognition_month
 * @property numeric $amount
 * @property int|null $currency_id
 * @property numeric $exchange_rate
 * @property string $status
 * @property int|null $journal_entry_id
 * @property Carbon|null $recognized_at
 * @property int|null $recognized_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SubscriptionBillingRecord $billingRecord
 * @property-read CustomerSubscription $customerSubscription
 * @property-read JournalEntry|null $journalEntry
 */
class SubscriptionRevenueSchedule extends Model
{
    /** @use HasFactory<SubscriptionRevenueScheduleFactory> */
    use HasFactory, HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_RECOGNIZED = 'recognized';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'subscription_billing_record_id',
        'customer_subscription_id',
        'recognition_month',
        'amount',
        'currency_id',
        'exchange_rate',
        'status',
        'journal_entry_id',
        'recognized_at',
        'recognized_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'recognition_month' => 'date',
        'amount' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'recognized_at' => 'datetime',
    ];

    public function billingRecord(): BelongsTo
    {
        return $this->belongsTo(SubscriptionBillingRecord::class, 'subscription_billing_record_id');
    }

    public function customerSubscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
