<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Tagihan pembayaran online atas faktur/langganan (T5B-PG-PR1, #1195). Nominal uang berupa string
 * desimal (BCMath), bukan float.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $payment_gateway_config_id
 * @property int $customer_id
 * @property int|null $customer_invoice_id
 * @property int|null $customer_subscription_id
 * @property int|null $pos_order_id
 * @property string $merchant_reference
 * @property string|null $provider_intent_id
 * @property string $idempotency_key
 * @property string $channel_category
 * @property string $channel_code
 * @property string $currency
 * @property string $exchange_rate
 * @property string $requested_amount
 * @property string $customer_surcharge_amount
 * @property string $paid_gross_amount
 * @property string $gateway_fee_amount
 * @property string $net_settled_amount
 * @property array<string, mixed>|null $presentation_payload
 * @property string $status
 * @property int|null $ar_receipt_id
 * @property int|null $fee_journal_entry_id
 * @property int|null $settled_bank_reconciliation_item_id
 * @property int|null $settlement_journal_entry_id
 * @property string|null $settlement_batch_ref
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PaymentIntent extends Model
{
    use HasPublicUlid;

    public const STATUS_CREATED = 'created';

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_OVERPAID_SETTLED = 'overpaid_settled';

    public const STATUS_LATE_PERIOD_REVIEW = 'late_period_review';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'payment_gateway_config_id',
        'customer_id',
        'customer_invoice_id',
        'customer_subscription_id',
        'pos_order_id',
        'merchant_reference',
        'provider_intent_id',
        'idempotency_key',
        'channel_category',
        'channel_code',
        'currency',
        'exchange_rate',
        'requested_amount',
        'customer_surcharge_amount',
        'paid_gross_amount',
        'gateway_fee_amount',
        'net_settled_amount',
        'presentation_payload',
        'status',
        'ar_receipt_id',
        'fee_journal_entry_id',
        'settled_bank_reconciliation_item_id',
        'settlement_journal_entry_id',
        'settlement_batch_ref',
        'expires_at',
        'paid_at',
        'cancelled_at',
        'created_by',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function paymentGatewayConfig(): BelongsTo
    {
        return $this->belongsTo(PaymentGatewayConfig::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function customerSubscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    /**
     * @return BelongsTo<ArReceipt, $this>
     */
    public function arReceipt(): BelongsTo
    {
        return $this->belongsTo(ArReceipt::class);
    }

    public function feeJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'fee_journal_entry_id');
    }

    public function settlementJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'settlement_journal_entry_id');
    }

    public function settledBankReconciliationItem(): BelongsTo
    {
        return $this->belongsTo(BankReconciliationItem::class, 'settled_bank_reconciliation_item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function webhookEvents(): HasMany
    {
        return $this->hasMany(PaymentWebhookEvent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:6',
            'requested_amount' => 'decimal:2',
            'customer_surcharge_amount' => 'decimal:2',
            'paid_gross_amount' => 'decimal:2',
            'gateway_fee_amount' => 'decimal:2',
            'net_settled_amount' => 'decimal:2',
            'presentation_payload' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }
}
