<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Event webhook SNAP BI yang diterima dan diproses (kesiapan PR3, #1621).
 *
 * Idempotensi dijaga unique `(snap_bi_connection_id, external_id, event_date_wib)`
 * dan `(snap_bi_connection_id, virtual_account_no, payment_request_id)`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $snap_bi_connection_id
 * @property string $external_id
 * @property Carbon $event_date_wib
 * @property string|null $virtual_account_no
 * @property string|null $payment_request_id
 * @property string $signature_mode
 * @property string $status
 * @property array<string, mixed> $payload
 * @property string|null $response_code
 * @property string|null $error_message
 * @property int|null $payment_intent_id
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read SnapBiConnection $snapBiConnection
 * @property-read PaymentIntent|null $paymentIntent
 *
 * @mixin \Eloquent
 */
class SnapBiWebhookEvent extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'snap_bi_connection_id',
        'external_id',
        'event_date_wib',
        'virtual_account_no',
        'payment_request_id',
        'signature_mode',
        'status',
        'payload',
        'response_code',
        'error_message',
        'payment_intent_id',
        'processed_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function snapBiConnection(): BelongsTo
    {
        return $this->belongsTo(SnapBiConnection::class);
    }

    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'snap_bi_connection_id' => 'integer',
            'event_date_wib' => 'date',
            'payload' => 'array',
            'payment_intent_id' => 'integer',
            'processed_at' => 'datetime',
        ];
    }
}
