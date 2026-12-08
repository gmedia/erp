<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\WebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu pengiriman webhook ke satu endpoint (T4E-PR2, #1091). Route key publik: `ulid`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $webhook_endpoint_id
 * @property int $company_id
 * @property string $event
 * @property string $idempotency_key
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property int|null $http_status
 * @property string|null $response_body
 * @property string|null $error_message
 * @property Carbon|null $next_retry_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WebhookEndpoint $endpoint
 *
 * @method static \Database\Factories\WebhookDeliveryFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookDelivery newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookDelivery newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookDelivery query()
 *
 * @mixin \Eloquent
 */
class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DEAD_LETTER = 'dead_letter';

    public const RESPONSE_BODY_LIMIT = 2048;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'webhook_endpoint_id',
        'company_id',
        'event',
        'idempotency_key',
        'payload',
        'status',
        'attempts',
        'http_status',
        'response_body',
        'error_message',
        'next_retry_at',
        'delivered_at',
    ];

    public function isReplayable(): bool
    {
        return in_array($this->status, [self::STATUS_FAILED, self::STATUS_DEAD_LETTER], true);
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'webhook_endpoint_id' => 'integer',
            'company_id' => 'integer',
            'payload' => 'array',
            'attempts' => 'integer',
            'http_status' => 'integer',
            'next_retry_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
