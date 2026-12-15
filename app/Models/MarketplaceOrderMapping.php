<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pemetaan pesanan marketplace (T6C-MKT-PR1, #1460): menghubungkan pesanan eksternal
 * pada satu koneksi marketplace ke sales order ERP (opsional).
 *
 * @property int $id
 * @property string $ulid
 * @property int $marketplace_connection_id
 * @property int|null $sales_order_id
 * @property string $external_order_id
 * @property string|null $external_status
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MarketplaceConnection $connection
 * @property-read SalesOrder|null $salesOrder
 *
 * @method static \Database\Factories\MarketplaceOrderMappingFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class MarketplaceOrderMapping extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'marketplace_connection_id',
        'sales_order_id',
        'external_order_id',
        'external_status',
        'metadata',
        'synced_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'marketplace_connection_id' => 'integer',
        'sales_order_id' => 'integer',
        'metadata' => 'array',
        'synced_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<MarketplaceConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(MarketplaceConnection::class, 'marketplace_connection_id');
    }

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }
}
