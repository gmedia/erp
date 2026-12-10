<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Models\PaymentWebhookEvent;

/**
 * Memangkas log webhook operasional (T5B-PG-PR6, #1212) sesuai kontrak {@see PaymentWebhookEvent::prunable()}:
 * hanya `ignored_duplicate` & `rejected_signature` berusia > 365 hari. Event `processed` dan
 * `quarantined_period_closed` tidak pernah dihapus (retensi arsip keuangan). Dihapus per chunk.
 */
class PrunePaymentWebhookEventsAction
{
    public const CHUNK_SIZE = 500;

    /**
     * @return int jumlah baris yang dihapus
     */
    public function execute(int $chunkSize = self::CHUNK_SIZE): int
    {
        $deleted = 0;
        $model = new PaymentWebhookEvent;

        do {
            $ids = $model->prunable()->orderBy('id')->limit($chunkSize)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += PaymentWebhookEvent::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === $chunkSize);

        return $deleted;
    }
}
