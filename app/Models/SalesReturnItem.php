<?php

namespace App\Models;

use App\Models\Concerns\ConvertsToStockUnit;
use Database\Factories\SalesReturnItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris retur penjualan (T1B-PR8). Tertaut ke baris DO asal agar batas retur dapat diverifikasi.
 * `unit_cost` selalu per satuan stok, sedangkan kuantitas dan `unit_price` memakai satuan dokumen (#2251).
 *
 * @property int $id
 * @property int $sales_return_id
 * @property int|null $delivery_order_item_id
 * @property int|null $sales_order_item_id
 * @property int|null $customer_invoice_item_id
 * @property int $product_id
 * @property int|null $unit_id
 * @property string $conversion_factor
 * @property string $quantity
 * @property string $unit_price
 * @property string $unit_cost
 * @property string $cogs_amount
 * @property string $subtotal
 * @property string $tax_amount
 * @property string $line_total
 * @property int|null $tax_group_id
 * @property string|null $notes
 * @property-read DeliveryOrderItem|null $deliveryOrderItem
 */
class SalesReturnItem extends Model
{
    /** @use HasFactory<SalesReturnItemFactory> */
    use ConvertsToStockUnit, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sales_return_id',
        'delivery_order_item_id',
        'sales_order_item_id',
        'customer_invoice_item_id',
        'product_id',
        'unit_id',
        'conversion_factor',
        'quantity',
        'unit_price',
        'unit_cost',
        'cogs_amount',
        'subtotal',
        'tax_amount',
        'line_total',
        'tax_group_id',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sales_return_id' => 'integer',
        'delivery_order_item_id' => 'integer',
        'sales_order_item_id' => 'integer',
        'customer_invoice_item_id' => 'integer',
        'product_id' => 'integer',
        'unit_id' => 'integer',
        'tax_group_id' => 'integer',
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'cogs_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    /**
     * @return BelongsTo<DeliveryOrderItem, $this>
     */
    public function deliveryOrderItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrderItem::class);
    }

    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class);
    }

    public function customerInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoiceItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class);
    }
}
