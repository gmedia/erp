<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\HasSupplierRelation;
use Database\Factories\SupplierReturnFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string|null $return_number
 * @property int $purchase_order_id
 * @property int|null $goods_receipt_id
 * @property int $supplier_id
 * @property int $warehouse_id
 * @property Carbon $return_date
 * @property string $reason
 * @property string $status
 * @property string|null $notes
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $confirmer
 * @property-read User|null $creator
 * @property-read TaxInvoice|null $activeNotaRetur
 * @property-read GoodsReceipt|null $goodsReceipt
 * @property-read Collection<int, SupplierReturnItem> $items
 * @property-read int|null $items_count
 * @property-read JournalEntry|null $journalEntry
 * @property-read PurchaseOrder $purchaseOrder
 * @property-read Supplier $supplier
 * @property-read Warehouse $warehouse
 *
 * @method static \Database\Factories\SupplierReturnFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereConfirmedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereConfirmedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereGoodsReceiptId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn wherePurchaseOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereReturnDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereReturnNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereSupplierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierReturn whereWarehouseId($value)
 *
 * @mixin \Eloquent
 */
class SupplierReturn extends Model
{
    /** @use HasFactory<SupplierReturnFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid, HasSupplierRelation;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'return_number',
        'purchase_order_id',
        'goods_receipt_id',
        'supplier_id',
        'warehouse_id',
        'return_date',
        'reason',
        'status',
        'notes',
        'journal_entry_id',
        'confirmed_by',
        'confirmed_at',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'return_date' => 'date',
        'confirmed_at' => 'datetime',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierReturnItem::class);
    }

    /**
     * Nota retur pembelian yang masih berlaku; paling banyak satu per retur (#2252).
     *
     * @return MorphOne<TaxInvoice, $this>
     */
    public function activeNotaRetur(): MorphOne
    {
        return $this->morphOne(TaxInvoice::class, 'source')
            ->where('direction', TaxInvoice::DIRECTION_INPUT)
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)
            ->where('status', '!=', TaxInvoice::STATUS_CANCELLED);
    }
}
