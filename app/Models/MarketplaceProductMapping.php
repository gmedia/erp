<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pemetaan produk marketplace (T6C-MKT-PR1, #1460): menghubungkan produk ERP ke
 * id produk/SKU eksternal pada satu koneksi marketplace.
 *
 * @property int $id
 * @property string $ulid
 * @property int $marketplace_connection_id
 * @property int $product_id
 * @property string $external_product_id
 * @property string|null $external_sku
 * @property string|null $safety_buffer_qty
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MarketplaceConnection $connection
 * @property-read Product $product
 *
 * @method static \Database\Factories\MarketplaceProductMappingFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class MarketplaceProductMapping extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'marketplace_connection_id',
        'product_id',
        'external_product_id',
        'external_sku',
        'safety_buffer_qty',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'marketplace_connection_id' => 'integer',
        'product_id' => 'integer',
        'safety_buffer_qty' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<MarketplaceConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(MarketplaceConnection::class, 'marketplace_connection_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
