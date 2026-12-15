<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceConnection;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Services\Marketplace\MarketplaceOrderSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Webhook marketplace publik (T6C-MKT-PR2, #1461): `POST /api/webhooks/marketplace/{connection}`.
 *
 * Tanpa sesi/auth: ULID koneksi menentukan perusahaan; verifikasi dilakukan per koneksi oleh
 * adapter (`verifyWebhook`). Koneksi nonaktif/tidak dikenal atau provider tanpa adapter -> 404.
 * Tanda tangan tidak valid -> 401 tanpa efek samping (tidak menulis order/pemetaan/log).
 *
 * Payload webhook mentah diteruskan ke adapter `parseOrderWebhook()` yang mengembalikan daftar
 * pesanan kanonis (lihat MarketplaceOrderSyncService untuk bentuk kanonis).
 */
class MarketplaceWebhookController extends Controller
{
    public function __construct(
        private readonly MarketplaceAdapterManager $manager,
        private readonly MarketplaceOrderSyncService $orders,
    ) {}

    public function receive(Request $request, string $connection): JsonResponse
    {
        $model = MarketplaceConnection::query()
            ->where('ulid', strtolower(trim($connection)))
            ->where('is_active', true)
            ->first();

        if ($model === null) {
            abort(404);
        }

        try {
            $adapter = $this->manager->forConnection($model);
        } catch (Throwable) {
            abort(404);
        }

        $secret = $model->webhook_secret;

        if (! is_string($secret) || trim($secret) === '') {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        try {
            $verified = $adapter->verifyWebhook($request, $model);
        } catch (Throwable) {
            $verified = false;
        }

        if (! $verified) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $decoded = json_decode($request->getContent(), true);
        $payload = is_array($decoded) ? $decoded : [];

        try {
            $mappings = $this->orders->ingestWebhookPayload($model, $payload);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Webhook processing failed.'], 500);
        }

        return response()->json([
            'status' => 'ok',
            'processed' => count($mappings),
        ]);
    }
}
