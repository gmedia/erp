<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Database\Factories\CustomerInvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $customer_invoice_id
 * @property int|null $product_id
 * @property int $account_id
 * @property string $description
 * @property numeric $quantity
 * @property int|null $unit_id
 * @property numeric $unit_price
 * @property numeric $discount_percent
 * @property numeric $tax_percent
 * @property int|null $tax_rule_id
 * @property numeric|null $dpp_multiplier_snapshot
 * @property numeric|null $dpp_amount
 * @property numeric|null $tax_amount
 * @property numeric $line_total
 * @property string|null $notes
 * @property int|null $sales_order_item_id
 * @property int|null $delivery_order_item_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesOrderItem|null $salesOrderItem
 * @property-read DeliveryOrderItem|null $deliveryOrderItem
 * @property-read Account $account
 * @property-read CustomerInvoice $customerInvoice
 * @property-read Product|null $product
 * @property-read TaxRule|null $taxRule
 * @property-read Unit|null $unit
 *
 * @method static \Database\Factories\CustomerInvoiceItemFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereAccountId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereCustomerInvoiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereDiscountPercent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereLineTotal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereTaxPercent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereUnitId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereUnitPrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomerInvoiceItem whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class CustomerInvoiceItem extends Model
{
    /** @use HasFactory<CustomerInvoiceItemFactory> */
    use BuildsAttributeCasts, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'customer_invoice_id',
        'product_id',
        'account_id',
        'description',
        'quantity',
        'unit_id',
        'unit_price',
        'discount_percent',
        'tax_percent',
        'tax_rule_id',
        'dpp_multiplier_snapshot',
        'dpp_amount',
        'tax_amount',
        'line_total',
        'notes',
        'sales_order_item_id',
        'delivery_order_item_id',
    ];

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    /**
     * Baris pesanan penjualan asal (null untuk baris faktur standalone).
     */
    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class);
    }

    /**
     * Baris surat jalan asal (null untuk baris yang tidak berasal dari pengiriman).
     */
    public function deliveryOrderItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrderItem::class);
    }

    protected function casts(): array
    {
        return [
            'sales_order_item_id' => 'integer',
            'delivery_order_item_id' => 'integer',
            ...$this->integerCasts(['tax_rule_id']),
            'dpp_multiplier_snapshot' => 'decimal:8',
            ...$this->decimalCasts([
                'quantity',
                'unit_price',
                'discount_percent',
                'tax_percent',
                'dpp_amount',
                'tax_amount',
                'line_total',
            ]),
        ];
    }
}
