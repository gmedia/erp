<?php

namespace App\Models;

use App\Actions\PaymentGateway\CancelActivePaymentIntentsAction;
use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasCustomerRelation;
use App\Models\Concerns\HasDocumentAttachment;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use App\Observers\CustomerInvoiceSubscriptionObserver;
use App\Services\Finance\Kontrabon\KontrabonService;
use Database\Factories\CustomerInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int|null $company_id
 * @property string $ulid
 * @property string|null $invoice_number
 * @property int $customer_id
 * @property int $branch_id
 * @property int $fiscal_year_id
 * @property Carbon $invoice_date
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
 * @property numeric $amount_received
 * @property numeric $credit_note_amount
 * @property numeric $withholding_tax_amount
 * @property numeric $down_payment_applied
 * @property numeric $amount_due
 * @property string $status
 * @property bool $is_opening_balance
 * @property string|null $notes
 * @property string|null $attachment_path
 * @property string|null $attachment_original_name
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property int|null $sent_by
 * @property Carbon|null $sent_at
 * @property int|null $sales_order_id
 * @property int|null $delivery_order_id
 * @property int|null $sales_order_milestone_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesOrder|null $salesOrder
 * @property-read SalesOrderBillingMilestone|null $salesOrderMilestone
 * @property-read Branch $branch
 * @property int|null $department_id
 * @property-read Department|null $department
 * @property-read User|null $creator
 * @property-read Collection<int, CreditNote> $creditNotes
 * @property-read int|null $credit_notes_count
 * @property-read Customer $customer
 * @property-read FiscalYear $fiscalYear
 * @property-read Kontrabon|null $activeKontrabon
 * @property-read Collection<int, CustomerInvoiceItem> $items
 * @property-read int|null $items_count
 * @property-read JournalEntry|null $journalEntry
 * @property-read Collection<int, ArReceiptAllocation> $receiptAllocations
 * @property-read int|null $receipt_allocations_count
 * @property-read Collection<int, CustomerDownPaymentAllocation> $downPaymentAllocations
 * @property-read Collection<int, ArReceipt> $receipts
 * @property-read int|null $receipts_count
 * @property-read User|null $sender
 * @property-read Collection<int, CustomerInvoiceReminder> $reminders
 *
 * @method static \Database\Factories\CustomerInvoiceFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereAmountDue($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereAmountReceived($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereCreditNoteAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereDiscountAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereDueDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereFiscalYearId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereGrandTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereInvoiceDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereInvoiceNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice wherePaymentTerms($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereSentAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereSentBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereSubtotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereTaxAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoice whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
#[ObservedBy(CustomerInvoiceSubscriptionObserver::class)]
class CustomerInvoice extends Model
{
    /** @use HasFactory<CustomerInvoiceFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasCustomerRelation, HasDocumentAttachment, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const ATTACHMENT_PURPOSE = 'customer_invoice_attachment';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'invoice_number',
        'customer_id',
        'branch_id',
        'department_id',
        'fiscal_year_id',
        'invoice_date',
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
        'amount_received',
        'credit_note_amount',
        'withholding_tax_amount',
        'down_payment_applied',
        'amount_due',
        'status',
        'is_opening_balance',
        'notes',
        'journal_entry_id',
        'created_by',
        'sent_by',
        'sent_at',
        'sales_order_id',
        'delivery_order_id',
        'sales_order_milestone_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'down_payment_applied' => '0.00',
    ];

    /**
     * Issue #356 baris 7: kolom DB ikut 0 untuk status tidak tertagih, bukan hanya
     * accessor. Dengan begitu filter, sort, export, dan agregasi cocok dengan nilai tampil.
     */
    protected static function booted(): void
    {
        static::saving(function (CustomerInvoice $invoice): void {
            if (in_array($invoice->status, ['draft', 'cancelled', 'void'], true)) {
                $invoice->amount_due = '0.00';
            }
        });

        // T5B-PG-PR5 (#1210): faktur yang dibatalkan/void/lunas (pelunasan manual, CreditNote penuh) membatalkan instruksi pembayaran online yang
        // masih aktif. Setelah commit agar panggilan ke penyedia tidak menahan transaksi dokumen.
        static::saved(function (CustomerInvoice $invoice): void {
            if ($invoice->wasChanged('status') && in_array($invoice->status, ['cancelled', 'void', 'paid'], true)) {
                DB::afterCommit(fn (): int => app(CancelActivePaymentIntentsAction::class)->execute($invoice));
            }

            if ($invoice->wasChanged('status') && $invoice->status === 'paid') {
                app(KontrabonService::class)->completeForDocument($invoice);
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

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * Pesanan penjualan asal (null untuk faktur standalone v1.4.0).
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * Surat jalan asal (null untuk faktur tanpa pengiriman barang).
     */
    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    /**
     * Termin milestone yang ditagih faktur ini (null bila bukan penagihan milestone).
     */
    public function salesOrderMilestone(): BelongsTo
    {
        return $this->belongsTo(SalesOrderBillingMilestone::class, 'sales_order_milestone_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CustomerInvoiceItem::class);
    }

    public function taxDocumentLines(): MorphMany
    {
        return $this->morphMany(TaxDocumentLine::class, 'taxable');
    }

    public function receiptAllocations(): HasMany
    {
        return $this->hasMany(ArReceiptAllocation::class);
    }

    /**
     * @return HasMany<CustomerDownPaymentAllocation, $this>
     */
    public function downPaymentAllocations(): HasMany
    {
        return $this->hasMany(CustomerDownPaymentAllocation::class);
    }

    /**
     * @return HasMany<CustomerInvoiceReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(CustomerInvoiceReminder::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function receipts(): HasManyThrough
    {
        return $this->hasManyThrough(
            ArReceipt::class,
            ArReceiptAllocation::class,
            'customer_invoice_id',
            'id',
            'id',
            'ar_receipt_id'
        );
    }

    public function updatePaymentStatus(): void
    {
        if (in_array($this->status, ['cancelled', 'void', 'draft'], true)) {
            return;
        }

        $total = $this->amountOf('grand_total');
        $balance = $this->balance();
        $settled = bcsub($total, $balance, 2);

        // Issue #375 (review #426 butir 5): status paid/partially_paid ikut turun bila settlement dibatalkan.
        // Invoice overdue tidak diturunkan di sini: overdue ditentukan oleh jatuh tempo, bukan settlement.
        if (bccomp($total, '0', 2) > 0 && bccomp($balance, '0', 2) <= 0) {
            $this->update(['status' => 'paid']);
        } elseif (bccomp($settled, '0', 2) > 0 && bccomp($balance, '0', 2) > 0) {
            $this->update(['status' => 'partially_paid']);
        } elseif (bccomp($settled, '0', 2) <= 0 && in_array($this->status, ['partially_paid', 'paid'], true)) {
            // Giro mundur ditolak (#1585): invoice yang kembali belum terbayar menjadi overdue
            // bila sudah melewati jatuh tempo, selain itu kembali ke sent.
            $this->update(['status' => $this->isPastDue() ? 'overdue' : 'sent']);
        }
    }

    /**
     * Menyimpan pengurang tagihan yang berubah, lalu menghitung ulang `amount_due` dan status pembayaran.
     *
     * @param  array<string, string>  $settlements  mis. `['credit_note_amount' => '1000.00']`
     */
    public function updateBalance(array $settlements): void
    {
        $this->fill($settlements);
        $this->update(['amount_due' => $this->balance()]);
        $this->updatePaymentStatus();
    }

    /**
     * Sisa tagihan. Satu-satunya rumus sisa faktur pelanggan (#2097), bersama dua tahap di bawahnya; laporan per
     * tanggal memakai AgingReportBoundaries. Bisa negatif bila pelunasan melebihi total.
     */
    public function balance(): string
    {
        return bcsub($this->balanceBeforeWithholding(), $this->amountOf('withholding_tax_amount'), 2);
    }

    /**
     * Sisa tagihan tanpa PPh dipotong. Dipakai saat baris atau pajak faktur dihitung ulang, yang sejak dulu tidak
     * mengurangi PPh dipotong; bedanya hanya terlihat pada faktur lama tanpa jurnal yang sudah dipotong PPh.
     */
    public function balanceBeforeWithholding(): string
    {
        return bcsub($this->balanceBeforeReceipts(), $this->amountOf('amount_received'), 2);
    }

    /**
     * Batas total alokasi penerimaan AR (kas, diskon, dan PPh dipotong).
     */
    public function balanceBeforeReceipts(): string
    {
        return bcsub(
            bcsub($this->amountOf('grand_total'), $this->amountOf('credit_note_amount'), 2),
            $this->amountOf('down_payment_applied'),
            2,
        );
    }

    /**
     * Sisa tagihan dari total tersimpan, minimum nol. Kolom `amount_due` selalu 0 selama draf (lihat booted()),
     * jadi nilainya harus dihitung ulang saat faktur dikirim.
     */
    public function outstandingAmountDue(): string
    {
        $balance = $this->balance();

        return bccomp($balance, '0', 2) > 0 ? $balance : '0.00';
    }

    /**
     * Draft, cancelled and void invoices are not collectible, so they never
     * expose an outstanding balance regardless of the stored column.
     */
    public function getAmountDueAttribute(mixed $value): mixed
    {
        if (in_array($this->status, ['draft', 'cancelled', 'void'], true)) {
            return '0.00';
        }

        return $value;
    }

    protected function casts(): array
    {
        return [
            'sales_order_id' => 'integer',
            'sales_order_milestone_id' => 'integer',
            'delivery_order_id' => 'integer',
            'is_opening_balance' => 'boolean',
            ...$this->dateCasts([
                'invoice_date',
                'due_date',
                'original_due_date',
                'sent_at',
            ]),
            'active_kontrabon_id' => 'integer',
            'exchange_rate' => 'decimal:6',
            'base_subtotal' => 'decimal:2',
            'base_tax_amount' => 'decimal:2',
            'base_grand_total' => 'decimal:2',
            ...$this->decimalCasts([
                'subtotal',
                'tax_amount',
                'discount_amount',
                'grand_total',
                'amount_received',
                'credit_note_amount',
                'withholding_tax_amount',
                'down_payment_applied',
                'amount_due',
            ]),
        ];
    }

    private function amountOf(string $column): string
    {
        return (string) ($this->getAttribute($column) ?? '0');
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
