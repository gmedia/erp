<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Nomor serial unik per produk (T2B-PR1, #991).
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $product_id
 * @property int|null $warehouse_id
 * @property int|null $product_lot_id
 * @property string $serial_number
 * @property string $status
 * @property int|null $goods_receipt_item_id
 * @property int|null $delivery_order_item_id
 * @property Carbon|null $warranty_end_date
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Product $product
 * @property-read Warehouse|null $warehouse
 * @property-read ProductLot|null $lot
 *
 * @mixin \Eloquent
 */
class ProductSerial extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const STATUS_IN_STOCK = 'in_stock';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_DISPATCHED = 'dispatched';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_SCRAPPED = 'scrapped';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'product_id',
        'warehouse_id',
        'product_lot_id',
        'serial_number',
        'status',
        'goods_receipt_item_id',
        'delivery_order_item_id',
        'warranty_end_date',
        'notes',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'branch_id',
                'company_id',
                'product_id',
                'warehouse_id',
                'product_lot_id',
                'goods_receipt_item_id',
                'delivery_order_item_id',
            ]),
            ...$this->dateCasts([
                'warranty_end_date',
            ]),
        ];
    }
}
