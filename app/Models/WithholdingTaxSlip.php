<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Bukti Potong PPh (blueprint T1A §3.2-E). Skema & model saja; alokasi dan controller di T1A-PR5.
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $direction
 * @property string $slip_number
 * @property Carbon $slip_date
 * @property int $tax_period_month
 * @property int $tax_period_year
 * @property int $tax_rule_id
 * @property int $account_id
 * @property int|null $customer_invoice_id
 * @property int|null $supplier_bill_id
 * @property int|null $ar_receipt_id
 * @property int|null $ap_payment_id
 * @property string $counterparty_name
 * @property string|null $counterparty_npwp_16
 * @property string|null $counterparty_nik
 * @property string|null $counterparty_nitku_22
 * @property string $dpp_amount
 * @property string $rate_percent_snapshot
 * @property string $withholding_amount
 * @property string $currency
 * @property string $tax_exchange_rate
 * @property string $withholding_amount_idr
 * @property string $status
 * @property int|null $coretax_export_batch_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TaxRule|null $taxRule
 * @property-read Branch|null $branch
 * @property-read SupplierBill|null $supplierBill
 * @property-read Collection<int, ApPaymentAllocation> $apPaymentAllocations
 *
 * @mixin \Eloquent
 */
class WithholdingTaxSlip extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const DIRECTION_RECEIVABLE_CREDIT = 'receivable_credit';

    public const DIRECTION_PAYABLE_WITHHELD = 'payable_withheld';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_ALLOCATED = 'allocated';

    public const STATUS_EXPORTED = 'exported';

    public const STATUS_VOID = 'void';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'direction',
        'slip_number',
        'slip_date',
        'tax_period_month',
        'tax_period_year',
        'tax_rule_id',
        'account_id',
        'customer_invoice_id',
        'supplier_bill_id',
        'ar_receipt_id',
        'ap_payment_id',
        'counterparty_name',
        'counterparty_npwp_16',
        'counterparty_nik',
        'counterparty_nitku_22',
        'dpp_amount',
        'rate_percent_snapshot',
        'withholding_amount',
        'currency',
        'tax_exchange_rate',
        'withholding_amount_idr',
        'status',
        'coretax_export_batch_id',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'slip_date' => 'date',
        'tax_period_month' => 'integer',
        'tax_period_year' => 'integer',
        'tax_rule_id' => 'integer',
        'account_id' => 'integer',
        'customer_invoice_id' => 'integer',
        'supplier_bill_id' => 'integer',
        'ar_receipt_id' => 'integer',
        'ap_payment_id' => 'integer',
        'dpp_amount' => 'decimal:2',
        'rate_percent_snapshot' => 'decimal:4',
        'withholding_amount' => 'decimal:2',
        'tax_exchange_rate' => 'decimal:6',
        'withholding_amount_idr' => 'decimal:2',
        'coretax_export_batch_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    public function arReceipt(): BelongsTo
    {
        return $this->belongsTo(ArReceipt::class);
    }

    public function apPayment(): BelongsTo
    {
        return $this->belongsTo(ApPayment::class);
    }

    /**
     * Baris pelunasan tagihan pemasok yang memakai bukti potong ini.
     */
    public function apPaymentAllocations(): HasMany
    {
        return $this->hasMany(ApPaymentAllocation::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
