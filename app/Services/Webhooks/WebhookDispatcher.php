<?php

namespace App\Services\Webhooks;

use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Titik masuk domain -> webhook (T4E-PR2, #1091). Hanya membuat baris `webhook_deliveries` dan
 * mengantre job (afterCommit); TIDAK PERNAH melakukan HTTP sinkron di request web / transaksi DB.
 */
class WebhookDispatcher
{
    public function __construct(private readonly WebhookPayloadSerializer $serializer) {}

    public static function pingIdempotencyKey(): string
    {
        return 'ping:' . strtolower((string) Str::ulid());
    }

    /**
     * Antrekan pengiriman event ke seluruh endpoint aktif perusahaan yang berlangganan event itu.
     * Idempoten per (endpoint, $idempotencyKey).
     *
     * @param  Model|array<string, mixed>  $subject  sumber data; hanya field daftar-putih yang dipakai
     * @return list<WebhookDelivery>
     */
    public function dispatchEvent(string $event, int $companyId, ?int $branchId, Model|array $subject, string $idempotencyKey): array
    {
        $data = $this->serializer->data($event, $subject);
        $deliveries = [];

        $endpoints = WebhookEndpoint::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            // Event company-wide ($branchId null) hanya ke endpoint company-wide; event cabang ke company-wide + cabang itu.
            ->where(fn ($b) => $branchId === null
                ? $b->whereNull('branch_id')
                : $b->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get();

        foreach ($endpoints as $endpoint) {
            if ($endpoint->subscribesTo($event)) {
                $deliveries[] = $this->queue($endpoint, $event, $data, $idempotencyKey);
            }
        }

        return $deliveries;
    }

    /**
     * Antrekan satu pengiriman ke endpoint tertentu (dipakai test-ping).
     *
     * @param  array<string, scalar|null>  $data  data yang sudah disaring serializer
     */
    public function queue(WebhookEndpoint $endpoint, string $event, array $data, string $idempotencyKey): WebhookDelivery
    {
        $delivery = WebhookDelivery::query()->createOrFirst(
            ['webhook_endpoint_id' => $endpoint->id, 'idempotency_key' => substr($idempotencyKey, 0, 120)],
            [
                'company_id' => $endpoint->company_id,
                'event' => $event,
                'payload' => ['event' => $event, 'data' => $data],
                'status' => WebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            DispatchWebhookDeliveryJob::dispatch($delivery->id);
        }

        return $delivery;
    }
}
