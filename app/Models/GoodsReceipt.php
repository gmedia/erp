<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\DocumentFxSnapshotService;
use Database\Factories\GoodsReceiptFactory;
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
 * @property string|null $gr_number
 * @property string $currency
 * @property numeric $exchange_rate
 * @property numeric|null $base_total_cost
 * @property int|null $purchase_order_id
 * @property int|null $subcontract_order_id
 * @property numeric $subcontract_conversion_cost
 * @property int $warehouse_id
 * @property Carbon $receipt_date
 * @property string|null $supplier_delivery_note
 * @property string $status
 * @property string|null $notes
 * @property int|null $journal_entry_id
 * @property int|null $received_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $confirmer
 * @property-read User|null $creator
 * @property-read Collection<int, GoodsReceiptItem> $items
 * @property-read int|null $items_count
 * @property-read JournalEntry|null $journalEntry
 * @property-read PurchaseOrder $purchaseOrder
 * @property-read Employee|null $receiver
 * @property-read Warehouse $warehouse
 * @property-read SubcontractOrder|null $subcontractOrder
 *
 * @method static \Database\Factories\GoodsReceiptFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereConfirmedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereConfirmedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereGrNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt wherePurchaseOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereReceiptDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereReceivedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereSupplierDeliveryNote($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|GoodsReceipt whereWarehouseId($value)
 *
 * @mixin \Eloquent
 */
class GoodsReceipt extends Model
{
    /** @use HasFactory<GoodsReceiptFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'gr_number',
        'purchase_order_id',
        'subcontract_order_id',
        'warehouse_id',
        'receipt_date',
        'supplier_delivery_note',
        'currency',
        'exchange_rate',
        'base_total_cost',
        'subcontract_conversion_cost',
        'status',
        'notes',
        'journal_entry_id',
        'received_by',
        'confirmed_by',
        'confirmed_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'receipt_date' => 'date',
        'confirmed_at' => 'datetime',
        'exchange_rate' => 'decimal:6',
        'base_total_cost' => 'decimal:2',
        'subcontract_order_id' => 'integer',
        'subcontract_conversion_cost' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saving(function (GoodsReceipt $goodsReceipt): void {
            $goodsReceipt->snapshotCurrencyAndExchangeRate();
        });
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function subcontractOrder(): BelongsTo
    {
        return $this->belongsTo(SubcontractOrder::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'received_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class);
    }

    /**
     * Mewarisi mata uang PO (atau mata uang fungsional perusahaan bila GR standalone) dan
     * men-snapshot kurs: 1.000000 untuk mata uang dasar, atau kurs eksplisit/PO/resolusi PSAK 10
     * untuk mata uang asing. Nilai eksplisit yang dikirim request selalu dihormati.
     */
    private function snapshotCurrencyAndExchangeRate(): void
    {
        $purchaseOrder = $this->purchase_order_id !== null
            ? PurchaseOrder::query()->find($this->purchase_order_id)
            : null;
        $companyId = $this->company_id !== null ? (int) $this->company_id : self::resolveCompanyIdFor($this);
        $functionalCurrency = DocumentFxCalculator::functionalCurrencyFor($companyId);

        $currency = strtoupper(trim((string) ($this->currency ?? '')));

        if ($currency === '' && $purchaseOrder !== null) {
            $currency = strtoupper(trim((string) $purchaseOrder->currency));
        }

        if ($currency === '') {
            $currency = $functionalCurrency;
        }

        $this->currency = $currency;

        if ($currency === $functionalCurrency) {
            $this->exchange_rate = '1.000000';

            return;
        }

        $attributes = $this->getAttributes();
        $hasExplicitRate = $this->exists
            ? $this->isDirty('exchange_rate')
            : array_key_exists('exchange_rate', $attributes)
                && $attributes['exchange_rate'] !== null
                && $attributes['exchange_rate'] !== '';

        if (! $this->exists || $this->isDirty('currency') || $hasExplicitRate) {
            $explicitRate = $hasExplicitRate ? trim((string) $attributes['exchange_rate']) : '';

            if ($explicitRate !== '' && bccomp($explicitRate, '0', 6) > 0) {
                $this->exchange_rate = bcadd($explicitRate, '0', 6);

                return;
            }
        } elseif (! $this->isDirty('currency')) {
            $storedRate = trim((string) ($this->exchange_rate ?? ''));

            if ($storedRate !== '' && bccomp($storedRate, '0', 6) > 0 && bccomp($storedRate, '1', 6) !== 0) {
                $this->exchange_rate = bcadd($storedRate, '0', 6);

                return;
            }
        }

        if ($purchaseOrder !== null && strtoupper(trim((string) $purchaseOrder->currency)) === $currency) {
            $poRate = trim((string) $purchaseOrder->exchange_rate);

            if ($poRate !== '' && bccomp($poRate, '0', 6) > 0 && bccomp($poRate, '1', 6) !== 0) {
                $this->exchange_rate = bcadd($poRate, '0', 6);

                return;
            }
        }

        $receiptDate = $this->getAttribute('receipt_date');
        $date = $receiptDate instanceof Carbon
            ? $receiptDate->toDateString()
            : (is_string($receiptDate) && $receiptDate !== '' ? $receiptDate : now()->toDateString());
        $branchId = Warehouse::query()->whereKey($this->warehouse_id)->value('branch_id');

        $this->exchange_rate = app(DocumentFxSnapshotService::class)->resolveRate(
            $currency,
            $date,
            $branchId !== null ? (int) $branchId : null,
            $companyId,
            null,
        );
    }
}
