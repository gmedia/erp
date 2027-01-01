<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Database\Factories\SupplierBillItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $supplier_bill_id
 * @property int|null $purchase_order_item_id
 * @property int|null $product_id
 * @property int $account_id
 * @property string $description
 * @property numeric $quantity
 * @property numeric $unit_price
 * @property numeric $discount_percent
 * @property numeric $tax_percent
 * @property int|null $tax_rule_id
 * @property numeric|null $dpp_multiplier_snapshot
 * @property numeric|null $dpp_amount
 * @property numeric|null $tax_amount
 * @property numeric $line_total
 * @property bool $is_opening_balance
 * @property string|null $match_status
 * @property int|null $goods_receipt_item_id
 * @property int|null $project_id
 * @property int|null $project_task_id
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read GoodsReceiptItem|null $goodsReceiptItem
 * @property-read Product|null $product
 * @property-read PurchaseOrderItem|null $purchaseOrderItem
 * @property-read SupplierBill $supplierBill
 * @property-read TaxRule|null $taxRule
 *
 * @method static \Database\Factories\SupplierBillItemFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereAccountId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereDiscountPercent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereGoodsReceiptItemId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereLineTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereSupplierBillId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereTaxPercent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereUnitPrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SupplierBillItem whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class SupplierBillItem extends Model
{
    /** @use HasFactory<SupplierBillItemFactory> */
    use BuildsAttributeCasts, HasFactory;

    /**
     * Baris saldo awal cutover (T7A-PR4, #1600) tidak ikut 3-way match (Track 8A).
     */
    public const MATCH_STATUS_NOT_REQUIRED = 'not_required';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'supplier_bill_id',
        'purchase_order_item_id',
        'product_id',
        'account_id',
        'description',
        'quantity',
        'unit_price',
        'discount_percent',
        'tax_percent',
        'tax_rule_id',
        'dpp_multiplier_snapshot',
        'dpp_amount',
        'tax_amount',
        'line_total',
        'is_opening_balance',
        'match_status',
        'goods_receipt_item_id',
        'project_id',
        'project_task_id',
        'notes',
    ];

    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    /**
     * Baris PO yang ditagih (T5B-PR4, #1295), dipakai untuk validasi kuantitas/harga.
     */
    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function projectTask(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class);
    }

    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->booleanCasts(['is_opening_balance']),
            ...$this->integerCasts(['project_id', 'project_task_id', 'tax_rule_id']),
            ...$this->decimalCasts([
                'quantity',
                'unit_price',
                'line_total',
                'dpp_amount',
                'tax_amount',
            ]),
            ...$this->decimalCasts([
                'discount_percent',
                'tax_percent',
            ]),
            'dpp_multiplier_snapshot' => 'decimal:8',
        ];
    }
}
