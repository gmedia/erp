<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\OmnichannelChannel;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use App\Services\Omnichannel\InboundMessageService;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Webhook omnichannel publik (T6C-CRM-PR3, #1454).
 *
 * Tanpa sesi/auth: kanal ber-ULID menentukan perusahaan, verifikasi dilakukan per kanal
 * oleh adapter (hash_equals). Kanal nonaktif/tidak dikenal dijawab 404.
 */
class OmnichannelWebhookController extends Controller
{
    public function verify(
        Request $request,
        string $channel,
        OmnichannelAdapterManager $manager,
    ): Response {
        $model = $this->resolveActiveChannel($channel);
        $adapter = $this->resolveAdapter($manager, $model);

        if ($adapter instanceof WhatsAppCloudAdapter) {
            $challenge = $adapter->webhookChallenge($request, $model);

            if (! is_string($challenge) || $challenge === '') {
                abort(403);
            }

            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        if (! $adapter->verifyWebhook($request, $model)) {
            abort(403);
        }

        return response()->json(['status' => 'ok']);
    }

    public function receive(
        Request $request,
        string $channel,
        OmnichannelAdapterManager $manager,
        InboundMessageService $inbound,
    ): JsonResponse {
        $model = $this->resolveActiveChannel($channel);
        $adapter = $this->resolveAdapter($manager, $model);

        if (! $adapter->verifyWebhook($request, $model)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $decoded = json_decode($request->getContent(), true);
        $payload = is_array($decoded) ? $decoded : [];

        $messages = $inbound->ingestPayload($model, $payload);

        return response()->json([
            'status' => 'ok',
            'processed' => count($messages),
        ]);
    }

    private function resolveActiveChannel(string $channelUlid): OmnichannelChannel
    {
        $channel = OmnichannelChannel::query()
            ->where('ulid', strtolower(trim($channelUlid)))
            ->where('is_active', true)
            ->first();

        if ($channel === null) {
            abort(404);
        }

        return $channel;
    }

    private function resolveAdapter(
        OmnichannelAdapterManager $manager,
        OmnichannelChannel $channel,
    ): OmnichannelChannelAdapter {
        try {
            return $manager->forChannel($channel);
        } catch (Throwable) {
            abort(404);
        }
    }
}
