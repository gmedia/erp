<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Selisih 3-way match PO-GR-Bill per item tagihan (T8A-PR1, #1635).
 *
 * Menyimpan kuantitas/harga pembanding, selisih harga komersial (51000) dan selisih kurs
 * PSAK 10 secara terpisah. URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $supplier_bill_id
 * @property int|null $supplier_bill_item_id
 * @property int|null $purchase_order_item_id
 * @property int|null $goods_receipt_item_id
 * @property string $exception_code
 * @property numeric|null $ordered_qty
 * @property numeric|null $net_received_qty
 * @property numeric|null $cumulative_billed_qty
 * @property numeric|null $po_unit_price
 * @property numeric|null $bill_net_unit_price
 * @property numeric $commercial_price_variance_base
 * @property numeric $fx_rate_delta_base
 * @property string $book_code
 * @property string $status
 * @property string|null $override_reason
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch $branch
 * @property-read SupplierBill $supplierBill
 * @property-read SupplierBillItem|null $supplierBillItem
 * @property-read PurchaseOrderItem|null $purchaseOrderItem
 * @property-read GoodsReceiptItem|null $goodsReceiptItem
 * @property-read User|null $approver
 *
 * @mixin \Eloquent
 */
class SupplierBillMatchException extends Model
{
    use AssignsCompanyId, BuildsAttributeCasts, HasPublicUlid;

    public const CODE_MISSING_PO_LINK = 'exception_missing_po_link';

    public const CODE_MISSING_GR = 'exception_missing_gr';

    public const CODE_QTY = 'exception_qty';

    public const CODE_PRICE = 'exception_price';

    public const STATUS_OPEN = 'open';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'supplier_bill_id',
        'supplier_bill_item_id',
        'purchase_order_item_id',
        'goods_receipt_item_id',
        'exception_code',
        'ordered_qty',
        'net_received_qty',
        'cumulative_billed_qty',
        'po_unit_price',
        'bill_net_unit_price',
        'commercial_price_variance_base',
        'fx_rate_delta_base',
        'book_code',
        'status',
        'override_reason',
        'approved_by',
        'approved_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    public function supplierBillItem(): BelongsTo
    {
        return $this->belongsTo(SupplierBillItem::class);
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'company_id',
                'branch_id',
                'supplier_bill_id',
                'supplier_bill_item_id',
                'purchase_order_item_id',
                'goods_receipt_item_id',
                'approved_by',
            ]),
            ...$this->decimalCasts([
                'ordered_qty',
                'net_received_qty',
                'cumulative_billed_qty',
                'po_unit_price',
                'bill_net_unit_price',
                'commercial_price_variance_base',
                'fx_rate_delta_base',
            ], 4),
            ...$this->datetimeCasts(['approved_at']),
        ];
    }
}
