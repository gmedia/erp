<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\HasSupplierRelation;
use App\Models\Concerns\LogsFinancialActivity;
use App\Services\Finance\Kontrabon\KontrabonService;
use Database\Factories\SupplierBillFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string|null $bill_number
 * @property int $supplier_id
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property int|null $purchase_order_id
 * @property int|null $goods_receipt_id
 * @property string|null $supplier_invoice_number
 * @property Carbon|null $supplier_invoice_date
 * @property Carbon $bill_date
 * @property Carbon $due_date
 * @property Carbon|null $original_due_date
 * @property int|null $active_kontrabon_id
 * @property string|null $payment_terms
 * @property string $currency
 * @property numeric $subtotal
 * @property numeric $tax_amount
 * @property numeric $discount_amount
 * @property numeric $grand_total
 * @property numeric $exchange_rate
 * @property numeric|null $base_subtotal
 * @property numeric|null $base_tax_amount
 * @property numeric|null $base_grand_total
 * @property numeric $amount_paid
 * @property numeric $amount_due
 * @property string $status
 * @property bool $is_opening_balance
 * @property string|null $notes
 * @property string|null $attachment_path
 * @property string|null $attachment_original_name
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property int|null $portal_account_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property int|null $department_id
 * @property-read Department|null $department
 * @property-read User|null $confirmer
 * @property-read User|null $creator
 * @property-read PortalAccount|null $portalAccount
 * @property-read FiscalYear $fiscalYear
 * @property-read GoodsReceipt|null $goodsReceipt
 * @property-read Kontrabon|null $activeKontrabon
 * @property-read Collection<int, SupplierBillItem> $items
 * @property-read int|null $items_count
 * @property-read JournalEntry|null $journalEntry
 * @property-read Collection<int, ApPaymentAllocation> $paymentAllocations
 * @property-read int|null $payment_allocations_count
 * @property-read Collection<int, ApPayment> $payments
 * @property-read int|null $payments_count
 * @property-read PurchaseOrder|null $purchaseOrder
 * @property-read Supplier $supplier
 *
 * @method static \Database\Factories\SupplierBillFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereAmountDue($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereAmountPaid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereBillDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereBillNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereConfirmedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereConfirmedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereDiscountAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereDueDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereFiscalYearId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereGoodsReceiptId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereGrandTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill wherePaymentTerms($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill wherePurchaseOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereSubtotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereSupplierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereSupplierInvoiceDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereSupplierInvoiceNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereTaxAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBill whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SupplierBill extends Model
{
    /** @use HasFactory<SupplierBillFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid, HasSupplierRelation, LogsFinancialActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'bill_number',
        'supplier_id',
        'branch_id',
        'department_id',
        'fiscal_year_id',
        'purchase_order_id',
        'goods_receipt_id',
        'supplier_invoice_number',
        'supplier_invoice_date',
        'bill_date',
        'due_date',
        'original_due_date',
        'active_kontrabon_id',
        'payment_terms',
        'currency',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'grand_total',
        'exchange_rate',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'amount_paid',
        'withholding_tax_amount',
        'amount_due',
        'status',
        'is_opening_balance',
        'notes',
        'attachment_path',
        'attachment_original_name',
        'journal_entry_id',
        'created_by',
        'portal_account_id',
        'confirmed_by',
        'confirmed_at',
    ];

    /**
     * Issue #356 baris 7: kolom DB ikut 0 untuk status tidak terbayar, bukan hanya accessor.
     */
    protected static function booted(): void
    {
        static::saving(function (SupplierBill $bill): void {
            if (in_array($bill->status, ['draft', 'cancelled', 'void', 'pending_match_approval'], true)) {
                $bill->amount_due = '0.00';
            }
        });

        static::updating(function (SupplierBill $bill): void {
            if (
                $bill->getOriginal('status') === 'pending_match_approval'
                && $bill->status === 'pending_match_approval'
                && ($bill->isDirty('amount_paid') || $bill->isDirty('withholding_tax_amount'))
            ) {
                throw ValidationException::withMessages([
                    'allocations' => [__('three_way_match.bill_not_payable')],
                ]);
            }
        });

        ApPaymentAllocation::creating(function (ApPaymentAllocation $allocation): void {
            $status = SupplierBill::query()->whereKey($allocation->supplier_bill_id)->value('status');

            if ($status !== 'pending_match_approval') {
                return;
            }

            $rows = request()->input('allocations', []);
            $index = null;

            if (is_array($rows)) {
                foreach ($rows as $rowIndex => $row) {
                    if (is_array($row) && (int) ($row['supplier_bill_id'] ?? 0) === (int) $allocation->supplier_bill_id) {
                        $index = $rowIndex;
                        break;
                    }
                }
            }

            $key = is_int($index) ? "allocations.{$index}.supplier_bill_id" : 'allocations';

            throw ValidationException::withMessages([
                $key => [__('three_way_match.bill_not_payable')],
            ]);
        });

        static::saved(function (SupplierBill $bill): void {
            if ($bill->wasChanged('status') && $bill->status === 'paid') {
                app(KontrabonService::class)->completeForDocument($bill);
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function activeKontrabon(): BelongsTo
    {
        return $this->belongsTo(Kontrabon::class, 'active_kontrabon_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Akun portal vendor yang mengajukan tagihan ini (T5B-PR4, #1295). Null untuk tagihan
     * yang dibuat staf internal.
     */
    public function portalAccount(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierBillItem::class);
    }

    public function taxDocumentLines(): MorphMany
    {
        return $this->morphMany(TaxDocumentLine::class, 'taxable');
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(ApPaymentAllocation::class);
    }

    /**
     * @return HasMany<SupplierBillMatchException, $this>
     */
    public function matchExceptions(): HasMany
    {
        return $this->hasMany(SupplierBillMatchException::class);
    }

    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(
            ApPayment::class,
            ApPaymentAllocation::class,
            'supplier_bill_id',
            'id',
            'id',
            'ap_payment_id',
        );
    }

    public function updatePaymentStatus(): void
    {
        if (in_array($this->status, ['cancelled', 'void', 'draft', 'pending_match_approval'], true)) {
            return;
        }

        $paid = (float) $this->amount_paid + (float) $this->withholding_tax_amount;
        $total = (float) $this->grand_total;

        if ($total > 0 && $paid >= $total) {
            $this->update(['status' => 'paid']);
        } elseif ($paid > 0 && $paid < $total) {
            $this->update(['status' => 'partially_paid']);
        } elseif ($paid <= 0 && in_array($this->status, ['partially_paid', 'paid'], true)) {
            // Issue #375 (review #426 butir 5): bill paid yang pembayarannya dibatalkan kembali ke confirmed.
            // Giro mundur ditolak (#1585): bila sudah lewat jatuh tempo, status menjadi overdue.
            $this->update(['status' => $this->isPastDue() ? 'overdue' : 'confirmed']);
        }
    }

    /**
     * Draft, cancelled, void and pending-match-approval bills are not payable,
     * so they never expose an outstanding balance regardless of the stored column.
     */
    public function getAmountDueAttribute(mixed $value): mixed
    {
        if (in_array($this->status, ['draft', 'cancelled', 'void', 'pending_match_approval'], true)) {
            return '0.00';
        }

        return $value;
    }

    protected function casts(): array
    {
        return [
            ...$this->booleanCasts(['is_opening_balance']),
            ...$this->dateCasts([
                'supplier_invoice_date',
                'bill_date',
                'due_date',
                'original_due_date',
            ]),
            'active_kontrabon_id' => 'integer',
            ...$this->decimalCasts([
                'subtotal',
                'tax_amount',
                'discount_amount',
                'grand_total',
                'amount_paid',
                'withholding_tax_amount',
                'amount_due',
            ]),
            'exchange_rate' => 'decimal:6',
            'base_subtotal' => 'decimal:2',
            'base_tax_amount' => 'decimal:2',
            'base_grand_total' => 'decimal:2',
            ...$this->datetimeCasts([
                'confirmed_at',
            ]),
        ];
    }

    private function isPastDue(): bool
    {
        $dueDate = $this->getAttribute('due_date');

        if ($dueDate instanceof Carbon) {
            return $dueDate->copy()->startOfDay()->lt(now()->startOfDay());
        }

        if (is_string($dueDate) && $dueDate !== '') {
            return Carbon::parse($dueDate)->startOfDay()->lt(now()->startOfDay());
        }

        return false;
    }
}
