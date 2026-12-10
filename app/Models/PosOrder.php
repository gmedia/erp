<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Pesanan POS native (T6C-POS-PR2, #1246): checkout online, open bill, split payment, dan jurnal POS.
 * Nominal uang berupa string desimal (BCMath), bukan float.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_terminal_id
 * @property int $pos_shift_id
 * @property string $order_number
 * @property string|null $client_ref_id
 * @property string $client_idempotency_key
 * @property int $cashier_user_id
 * @property int|null $customer_id
 * @property string $tax_treatment
 * @property string|null $counterparty_name
 * @property string|null $counterparty_npwp_16
 * @property string|null $counterparty_nik
 * @property string|null $counterparty_nitku_22
 * @property string|null $counterparty_address
 * @property Carbon $transacted_at
 * @property Carbon $effective_posting_date
 * @property int $tax_period_year
 * @property int $tax_period_month
 * @property string $tax_status
 * @property string $currency
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $rounding_amount
 * @property string $grand_total
 * @property string $paid_total
 * @property string $change_amount
 * @property string $cogs_total
 * @property string $status
 * @property string $stock_reconciliation_status
 * @property int|null $tax_invoice_id
 * @property int|null $coretax_export_batch_id
 * @property int|null $sales_journal_entry_id
 * @property int|null $cogs_journal_entry_id
 * @property int|null $voided_by_user_id
 * @property string|null $void_reason
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read PosTerminal $posTerminal
 * @property-read PosShift $posShift
 * @property-read User $cashier
 * @property-read Customer|null $customer
 * @property-read JournalEntry|null $salesJournalEntry
 * @property-read JournalEntry|null $cogsJournalEntry
 * @property-read Collection<int, PosOrderItem> $items
 * @property-read Collection<int, PosPayment> $payments
 * @property-read Collection<int, PosStockVariance> $stockVariances
 * @property-read Collection<int, PaymentIntent> $paymentIntents
 *
 * @mixin \Eloquent
 */
/**
 * Pesanan POS native (T6C-POS-PR2, #1246): checkout online, open bill, split payment, dan jurnal POS.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_terminal_id
 * @property int $pos_shift_id
 * @property string $order_number
 * @property string|null $client_ref_id
 * @property string $client_idempotency_key
 * @property int $cashier_user_id
 * @property int|null $customer_id
 * @property string $tax_treatment
 * @property string|null $counterparty_name
 * @property string|null $counterparty_npwp_16
 * @property string|null $counterparty_nik
 * @property string|null $counterparty_nitku_22
 * @property string|null $counterparty_address
 * @property Carbon $transacted_at
 * @property Carbon $effective_posting_date
 * @property int $tax_period_year
 * @property int $tax_period_month
 * @property string $tax_status
 * @property string $currency
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $rounding_amount
 * @property string $grand_total
 * @property string $paid_total
 * @property string $change_amount
 * @property string $cogs_total
 * @property string $status
 * @property string $stock_reconciliation_status
 * @property int|null $tax_invoice_id
 * @property int|null $coretax_export_batch_id
 * @property int|null $sales_journal_entry_id
 * @property int|null $cogs_journal_entry_id
 * @property int|null $voided_by_user_id
 * @property string|null $void_reason
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read PosTerminal $posTerminal
 * @property-read PosShift $posShift
 * @property-read User $cashier
 * @property-read Customer|null $customer
 * @property-read JournalEntry|null $salesJournalEntry
 * @property-read JournalEntry|null $cogsJournalEntry
 * @property-read Collection<int, PosOrderItem> $items
 * @property-read Collection<int, PosPayment> $payments
 * @property-read Collection<int, PosStockVariance> $stockVariances
 * @property-read Collection<int, PaymentIntent> $paymentIntents
 */
class PosOrder extends Model
{
    use HasPublicUlid;

    public const TAX_TREATMENT_DIGUNGGUNG = 'digunggung';

    public const TAX_TREATMENT_STANDARD_TAX_INVOICE = 'standard_tax_invoice';

    public const TAX_STATUS_READY = 'ready';

    public const TAX_STATUS_PENDING_CLOSED_PERIOD_REVIEW = 'pending_closed_period_review';

    public const TAX_STATUS_EXPORTED = 'exported';

    public const TAX_STATUS_AMENDMENT_DRAFT = 'amendment_draft';

    public const STATUS_OPEN_BILL = 'open_bill';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_LATE_PERIOD_REVIEW = 'late_period_review';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_REFUNDED = 'refunded';

    public const STOCK_ALLOCATED = 'allocated';

    public const STOCK_SHORTAGE_PENDING = 'shortage_pending';

    public const STOCK_RECONCILED = 'reconciled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'pos_terminal_id',
        'pos_shift_id',
        'order_number',
        'client_ref_id',
        'client_idempotency_key',
        'cashier_user_id',
        'customer_id',
        'tax_treatment',
        'counterparty_name',
        'counterparty_npwp_16',
        'counterparty_nik',
        'counterparty_nitku_22',
        'counterparty_address',
        'transacted_at',
        'effective_posting_date',
        'tax_period_year',
        'tax_period_month',
        'tax_status',
        'currency',
        'subtotal',
        'discount_amount',
        'dpp_amount',
        'tax_amount',
        'rounding_amount',
        'grand_total',
        'paid_total',
        'change_amount',
        'cogs_total',
        'status',
        'stock_reconciliation_status',
        'tax_invoice_id',
        'coretax_export_batch_id',
        'sales_journal_entry_id',
        'cogs_journal_entry_id',
        'voided_by_user_id',
        'void_reason',
        'notes',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<PosTerminal, $this>
     */
    public function posTerminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class);
    }

    /**
     * @return BelongsTo<PosShift, $this>
     */
    public function posShift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function taxInvoice(): BelongsTo
    {
        return $this->belongsTo(TaxInvoice::class);
    }

    public function coretaxExportBatch(): BelongsTo
    {
        return $this->belongsTo(CoretaxExportBatch::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function salesJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'sales_journal_entry_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function cogsJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'cogs_journal_entry_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * @return HasMany<PosOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PosOrderItem::class);
    }

    /**
     * @return HasMany<PosPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class);
    }

    /**
     * @return HasMany<PosStockVariance, $this>
     */
    public function stockVariances(): HasMany
    {
        return $this->hasMany(PosStockVariance::class);
    }

    /**
     * @return HasMany<PaymentIntent, $this>
     */
    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transacted_at' => 'datetime',
            'effective_posting_date' => 'date',
            'tax_period_year' => 'integer',
            'tax_period_month' => 'integer',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'dpp_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'cogs_total' => 'decimal:2',
        ];
    }
}
