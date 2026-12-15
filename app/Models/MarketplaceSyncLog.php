<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Log sinkronisasi marketplace (T6C-MKT-PR1, #1460): jejak satu operasi sinkronisasi
 * masuk/keluar pada sebuah koneksi. Hanya memiliki `created_at` (tanpa `updated_at`).
 *
 * @property int $id
 * @property int $marketplace_connection_id
 * @property string $direction
 * @property string $entity_type
 * @property int|null $entity_id
 * @property string $status
 * @property string|null $message
 * @property array<string, mixed>|null $payload
 * @property Carbon $created_at
 * @property-read MarketplaceConnection $connection
 *
 * @method static \Database\Factories\MarketplaceSyncLogFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class MarketplaceSyncLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_OUTBOUND = 'outbound';

    /**
     * @var list<string>
     */
    public const DIRECTIONS = [
        self::DIRECTION_INBOUND,
        self::DIRECTION_OUTBOUND,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'marketplace_connection_id',
        'direction',
        'entity_type',
        'entity_id',
        'status',
        'message',
        'payload',
        'created_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'marketplace_connection_id' => 'integer',
        'entity_id' => 'integer',
        'payload' => 'array',
    ];

    /**
     * @return BelongsTo<MarketplaceConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(MarketplaceConnection::class, 'marketplace_connection_id');
    }
}
