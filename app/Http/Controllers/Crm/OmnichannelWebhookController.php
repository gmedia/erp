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
 * oleh adapter (hash_equals) dengan kontrak fail-closed. Kanal tanpa rahasia webhook
 * atau adapter yang melempar exception selalu ditolak; kanal nonaktif/tidak dikenal 404.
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

        if (! $this->hasWebhookSecret($model)) {
            abort(403);
        }

        if ($adapter instanceof WhatsAppCloudAdapter) {
            try {
                $challenge = $adapter->webhookChallenge($request, $model);
            } catch (Throwable) {
                $challenge = null;
            }

            if (! is_string($challenge) || $challenge === '') {
                abort(403);
            }

            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        try {
            $verified = $adapter->verifyWebhook($request, $model);
        } catch (Throwable) {
            $verified = false;
        }

        if (! $verified) {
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

        if (! $this->hasWebhookSecret($model)) {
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

        $messages = $inbound->ingestPayload($model, $payload);

        return response()->json([
            'status' => 'ok',
            'processed' => count($messages),
        ]);
    }

    private function hasWebhookSecret(OmnichannelChannel $channel): bool
    {
        $credentials = is_array($channel->credentials) ? $channel->credentials : [];
        $config = is_array($channel->config) ? $channel->config : [];

        foreach (['app_secret', 'webhook_secret', 'verify_token'] as $key) {
            foreach ([$credentials[$key] ?? null, $config[$key] ?? null] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return true;
                }
            }
        }

        return false;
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
