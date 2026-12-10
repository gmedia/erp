<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Log event webhook pembayaran (T5B-PG-PR1, #1195). Hanya event operasional (duplikat / tanda
 * tangan ditolak) yang dapat dipangkas; event `processed` mengikuti retensi arsip keuangan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $payment_gateway_config_id
 * @property int|null $payment_intent_id
 * @property string $driver
 * @property string $provider_event_id
 * @property string $payload_sha256
 * @property bool $signature_verified
 * @property string $processing_status
 * @property array<string, mixed> $headers_redacted
 * @property array<string, mixed> $raw_payload
 * @property string|null $error_message
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PaymentWebhookEvent extends Model
{
    use HasPublicUlid, Prunable;

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED_DUPLICATE = 'ignored_duplicate';

    public const STATUS_REJECTED_SIGNATURE = 'rejected_signature';

    public const STATUS_QUARANTINED_PERIOD_CLOSED = 'quarantined_period_closed';

    public const STATUS_FAILED_RETRYABLE = 'failed_retryable';

    /** Usia minimum (hari) sebelum event operasional dipangkas. */
    public const PRUNE_AFTER_DAYS = 365;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'payment_gateway_config_id',
        'payment_intent_id',
        'driver',
        'provider_event_id',
        'payload_sha256',
        'signature_verified',
        'processing_status',
        'headers_redacted',
        'raw_payload',
        'error_message',
        'received_at',
        'processed_at',
    ];

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereIn('processing_status', [self::STATUS_IGNORED_DUPLICATE, self::STATUS_REJECTED_SIGNATURE])
            ->where('received_at', '<', now()->subDays(self::PRUNE_AFTER_DAYS));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function paymentGatewayConfig(): BelongsTo
    {
        return $this->belongsTo(PaymentGatewayConfig::class);
    }

    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signature_verified' => 'boolean',
            'headers_redacted' => 'array',
            'raw_payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
