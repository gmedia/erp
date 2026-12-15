<?php

declare(strict_types=1);

namespace App\Services\Omnichannel\Adapters;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\DTOs\Omnichannel\InboundMessage;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Adapter WhatsApp Cloud API (Graph API) untuk omnichannel CRM (T6C-CRM-PR2, #1453).
 *
 * - Verifikasi webhook GET: hub.mode/hub.verify_token/hub.challenge terhadap config kanal.
 * - Verifikasi POST: wajib `app_secret` + tanda tangan X-Hub-Signature-256 (fail-closed).
 * - Parsing pesan masuk: contacts/messages, teks + metadata media, id eksternal, timestamp.
 * - Pengiriman keluar: POST /{api_version}/{phone_number_id}/messages memakai base URL
 *   konfigurasi instalasi (override per-channel ditolak/diabaikan).
 * - Kredensial dibaca per kanal dari `credentials`/`config` (tidak ada kredensial global).
 */
class WhatsAppCloudAdapter implements OmnichannelChannelAdapter
{
    private const DEFAULT_API_VERSION = 'v20.0';

    private const DEFAULT_BASE_URL = 'https://graph.facebook.com';

    private const DEFAULT_TIMEOUT_SECONDS = 15;

    private const MEDIA_TYPES = ['image', 'document', 'audio', 'video', 'sticker'];

    public function channelType(): string
    {
        return OmnichannelChannel::TYPE_WHATSAPP;
    }

    public function verifyWebhook(Request $request, OmnichannelChannel $channel): bool
    {
        if ($request->isMethod('GET')) {
            return $this->verifySubscription($request, $channel);
        }

        if (! $request->isMethod('POST')) {
            return false;
        }

        // POST tidak boleh memakai jalur verifikasi subscription (hub.mode/hub.*)
        // atau token-only fallback; wajib HMAC X-Hub-Signature-256 dengan app_secret (#1489).
        $query = $request->query();

        if (
            $this->queryValue($query, 'hub.mode', 'hub_mode') !== null
            || $this->queryValue($query, 'hub.verify_token', 'hub_verify_token') !== null
            || $this->queryValue($query, 'hub.challenge', 'hub_challenge') !== null
        ) {
            return false;
        }

        $secret = $this->configValue($channel, 'app_secret');

        if ($secret === null) {
            return false;
        }

        $signature = $request->header('X-Hub-Signature-256');

        if (! is_string($signature) || $signature === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Nilai hub.challenge untuk GET verification yang valid; null bila tidak valid.
     */
    public function webhookChallenge(Request $request, OmnichannelChannel $channel): ?string
    {
        if (! $request->isMethod('GET') || ! $this->verifyWebhook($request, $channel)) {
            return null;
        }

        $query = $request->query();
        $challenge = $this->queryValue($query, 'hub.challenge', 'hub_challenge');

        return $challenge;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<InboundMessage>
     */
    public function parseInbound(array $payload): array
    {
        $entries = $payload['entry'] ?? null;
        if (! is_array($entries)) {
            return [];
        }

        $messages = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $changes = $entry['changes'] ?? null;
            if (! is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (! is_array($change)) {
                    continue;
                }

                $value = $change['value'] ?? null;
                if (! is_array($value)) {
                    continue;
                }

                $messages = [...$messages, ...$this->parseValue($value)];
            }
        }

        return $messages;
    }

    /**
     * @param  array<int, mixed>  $attachments
     * @return array<string, mixed>
     */
    public function sendMessage(
        OmnichannelChannel $channel,
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
    ): array {
        if (! $channel->is_active) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'channel is inactive');
        }

        $phoneNumberId = $this->requiredConfig($channel, 'phone_number_id');
        $accessToken = $this->requiredConfig($channel, 'access_token');
        $apiVersion = $this->configValue($channel, 'api_version')
            ?? $this->configString('omnichannel.whatsapp.api_version')
            ?? self::DEFAULT_API_VERSION;
        // Base URL hanya dari konfigurasi instalasi, tidak pernah dari channel (#1489).
        $baseUrl = $this->resolveBaseUrl();

        $recipient = trim($conversation->contact_handle);
        if ($recipient === '') {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'conversation has no contact handle');
        }

        $attachments = $this->resolveUploadedAttachments(
            $attachments,
            $accessToken,
            $baseUrl,
            $apiVersion,
            $phoneNumberId,
        );
        $payload = $this->buildOutboundPayload($recipient, $body, $attachments);
        $url = sprintf('%s/%s/%s/messages', $baseUrl, trim($apiVersion, '/'), $phoneNumberId);

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->asJson()
                ->timeout(self::DEFAULT_TIMEOUT_SECONDS)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'connection error', $e);
        } catch (Throwable $e) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'request error', $e);
        }

        if (! $response->successful()) {
            throw OmnichannelAdapterException::forChannel(
                'whatsapp',
                'Graph API returned HTTP ' . $response->status(),
            );
        }

        $responseBody = $response->json();
        $externalId = null;

        if (is_array($responseBody)) {
            $responseMessages = $responseBody['messages'] ?? null;
            if (is_array($responseMessages)) {
                $first = $responseMessages[0] ?? null;
                if (is_array($first) && is_string($first['id'] ?? null) && $first['id'] !== '') {
                    $externalId = $first['id'];
                }
            }
        }

        return [
            'external_message_id' => $externalId,
            'sent_at' => Carbon::now(),
            'status' => 'sent',
            'metadata' => [
                'provider' => 'whatsapp_cloud_api',
                'phone_number_id' => $phoneNumberId,
            ],
        ];
    }

    public function testConnection(OmnichannelChannel $channel): bool
    {
        if (! $channel->is_active) {
            return false;
        }

        $phoneNumberId = $this->configValue($channel, 'phone_number_id');
        $accessToken = $this->configValue($channel, 'access_token');

        if ($phoneNumberId === null || $accessToken === null) {
            return false;
        }

        $apiVersion = $this->configValue($channel, 'api_version')
            ?? $this->configString('omnichannel.whatsapp.api_version')
            ?? self::DEFAULT_API_VERSION;
        $baseUrl = $this->resolveBaseUrl();
        $url = sprintf('%s/%s/%s', $baseUrl, trim($apiVersion, '/'), $phoneNumberId);

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(self::DEFAULT_TIMEOUT_SECONDS)
                ->get($url);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function verifySubscription(Request $request, OmnichannelChannel $channel): bool
    {
        $query = $request->query();
        $mode = $this->queryValue($query, 'hub.mode', 'hub_mode');

        if ($mode !== null && $mode !== 'subscribe') {
            return false;
        }

        $token = $this->queryValue($query, 'hub.verify_token', 'hub_verify_token');

        if ($token === null) {
            return false;
        }

        $configured = $this->configValue($channel, 'verify_token');

        return $configured !== null && hash_equals($configured, $token);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return list<InboundMessage>
     */
    private function parseValue(array $value): array
    {
        $contactNames = [];
        $rawContacts = $value['contacts'] ?? null;

        if (is_array($rawContacts)) {
            foreach ($rawContacts as $contact) {
                if (! is_array($contact)) {
                    continue;
                }

                $waId = $this->stringOrNull($contact['wa_id'] ?? null);
                if ($waId === null) {
                    continue;
                }

                $profile = $contact['profile'] ?? null;
                $name = is_array($profile) ? $this->stringOrNull($profile['name'] ?? null) : null;
                $contactNames[$waId] = $name;
            }
        }

        $metadataValue = $value['metadata'] ?? null;
        $phoneNumberId = is_array($metadataValue)
            ? $this->stringOrNull($metadataValue['phone_number_id'] ?? null)
            : null;
        $displayPhoneNumber = is_array($metadataValue)
            ? $this->stringOrNull($metadataValue['display_phone_number'] ?? null)
            : null;

        $rawMessages = $value['messages'] ?? null;
        if (! is_array($rawMessages)) {
            return [];
        }

        $messages = [];

        foreach ($rawMessages as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $from = $this->stringOrNull($raw['from'] ?? null);
            if ($from === null) {
                continue;
            }

            $type = $this->stringOrNull($raw['type'] ?? null) ?? 'text';
            $body = '';
            $attachments = [];

            $typePayload = $raw[$type] ?? null;

            if ($type === 'text' && is_array($typePayload)) {
                $body = (string) ($typePayload['body'] ?? '');
            } elseif (is_array($typePayload) && in_array($type, self::MEDIA_TYPES, true)) {
                $caption = $this->stringOrNull($typePayload['caption'] ?? null);
                $body = $caption ?? '[' . $type . ']';
                $attachments[] = $this->cleanArray([
                    'type' => $type,
                    'id' => $this->stringOrNull($typePayload['id'] ?? null),
                    'mime_type' => $this->stringOrNull($typePayload['mime_type'] ?? null),
                    'filename' => $this->stringOrNull($typePayload['filename'] ?? null),
                    'caption' => $caption,
                    'sha256' => $this->stringOrNull($typePayload['sha256'] ?? null),
                    'url' => $this->stringOrNull($typePayload['url'] ?? null),
                ]);
            } elseif (is_array($typePayload)) {
                $body = '[' . $type . ']';
                $attachments[] = $this->cleanArray([
                    'type' => $type,
                    'payload' => $typePayload,
                ]);
            }

            $timestamp = $this->stringOrNull($raw['timestamp'] ?? null);

            $messages[] = new InboundMessage(
                externalMessageId: $this->stringOrNull($raw['id'] ?? null),
                contactHandle: $from,
                contactName: $contactNames[$from] ?? null,
                body: $body,
                attachments: $attachments,
                metadata: $this->cleanArray([
                    'provider' => 'whatsapp_cloud_api',
                    'message_type' => $type,
                    'phone_number_id' => $phoneNumberId,
                    'display_phone_number' => $displayPhoneNumber,
                    'raw_timestamp' => $timestamp,
                ]),
                sentAt: $this->parseTimestamp($timestamp),
                email: null,
                phone: $from,
            );
        }

        return $messages;
    }

    /**
     * @param  array<int, mixed>  $attachments
     * @return array<int, mixed>
     */
    private function resolveUploadedAttachments(
        array $attachments,
        string $accessToken,
        string $baseUrl,
        string $apiVersion,
        string $phoneNumberId,
    ): array {
        $resolved = [];

        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                $resolved[] = $attachment;

                continue;
            }

            $disk = $attachment['disk'] ?? null;
            $path = $attachment['path'] ?? null;

            if (! is_string($disk) || ! is_string($path) || $disk === '' || $path === '') {
                $resolved[] = $attachment;

                continue;
            }

            $resolved[] = $this->uploadMediaAttachment(
                $attachment,
                $accessToken,
                $baseUrl,
                $apiVersion,
                $phoneNumberId,
            );
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $attachment
     * @return array{type: string, id: string, filename: string}
     */
    private function uploadMediaAttachment(
        array $attachment,
        string $accessToken,
        string $baseUrl,
        string $apiVersion,
        string $phoneNumberId,
    ): array {
        $disk = (string) ($attachment['disk'] ?? '');
        $path = (string) ($attachment['path'] ?? '');
        $allowedDisk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        $folder = trim((string) config('uploads.purposes.omnichannel_attachment.folder', 'omnichannel/attachments'), '/');
        $normalized = ltrim(str_replace('\\', '/', $path), '/');

        if (
            $disk !== $allowedDisk
            || $folder === ''
            || $normalized === ''
            || str_contains($normalized, '..')
            || ! str_starts_with($normalized, $folder . '/')
        ) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'invalid attachment descriptor');
        }

        $mimeType = is_string($attachment['mime_type'] ?? null) && trim($attachment['mime_type']) !== ''
            ? trim($attachment['mime_type'])
            : 'application/octet-stream';
        $filename = is_string($attachment['filename'] ?? null) && trim($attachment['filename']) !== ''
            ? basename(trim($attachment['filename']))
            : basename($normalized);
        $type = match (true) {
            str_starts_with(strtolower($mimeType), 'image/') => 'image',
            str_starts_with(strtolower($mimeType), 'video/') => 'video',
            str_starts_with(strtolower($mimeType), 'audio/') => 'audio',
            default => 'document',
        };

        $stream = Storage::disk($disk)->readStream($normalized);

        if (! is_resource($stream)) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'attachment file missing');
        }

        $mediaUrl = sprintf('%s/%s/%s/media', $baseUrl, trim($apiVersion, '/'), $phoneNumberId);

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(self::DEFAULT_TIMEOUT_SECONDS)
                ->attach('file', $stream, $filename, ['Content-Type' => $mimeType])
                ->post($mediaUrl, ['messaging_product' => 'whatsapp']);
        } catch (ConnectionException $e) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'media upload connection error', $e);
        } catch (Throwable $e) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'media upload request error', $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $response->successful()) {
            throw OmnichannelAdapterException::forChannel(
                'whatsapp',
                'media upload returned HTTP ' . $response->status(),
            );
        }

        $body = $response->json();
        $mediaId = is_array($body) ? $this->stringOrNull($body['id'] ?? null) : null;

        if ($mediaId === null) {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'media upload missing id');
        }

        return [
            'type' => $type,
            'id' => $mediaId,
            'filename' => $filename,
        ];
    }

    private function resolveBaseUrl(): string
    {
        $configured = $this->configString('omnichannel.whatsapp.base_url') ?? self::DEFAULT_BASE_URL;
        $parts = parse_url($configured);

        if (
            ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ! is_string($parts['host'] ?? null)
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return self::DEFAULT_BASE_URL;
        }

        return rtrim($configured, '/');
    }

    /**
     * @param  array<int, mixed>  $attachments
     * @return array<string, mixed>
     */
    private function buildOutboundPayload(string $recipient, string $body, array $attachments): array
    {
        if ($attachments !== []) {
            $first = $attachments[0] ?? null;

            if (is_array($first)) {
                $type = $this->stringOrNull($first['type'] ?? $first['media_type'] ?? null);
                $mediaId = $this->stringOrNull($first['id'] ?? $first['media_id'] ?? null);
                $link = $this->stringOrNull($first['link'] ?? $first['url'] ?? null);

                if ($type !== null && in_array($type, self::MEDIA_TYPES, true) && ($mediaId !== null || $link !== null)) {
                    $media = $this->cleanArray([
                        'id' => $mediaId,
                        'link' => $link,
                    ]);

                    if ($body !== '' && in_array($type, ['image', 'document', 'video'], true)) {
                        $media['caption'] = $body;
                    }

                    return [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => $recipient,
                        'type' => $type,
                        $type => $media,
                    ];
                }
            }
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipient,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];
    }

    private function parseTimestamp(?string $timestamp): ?Carbon
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        if (ctype_digit($timestamp)) {
            return Carbon::createFromTimestampUTC((int) $timestamp);
        }

        try {
            return Carbon::parse($timestamp);
        } catch (Throwable) {
            return null;
        }
    }

    private function configValue(OmnichannelChannel $channel, string $key): ?string
    {
        $credentials = is_array($channel->credentials) ? $channel->credentials : [];
        $config = is_array($channel->config) ? $channel->config : [];
        $value = $credentials[$key] ?? $config[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function requiredConfig(OmnichannelChannel $channel, string $key): string
    {
        $value = $this->configValue($channel, $key);

        if ($value === null) {
            throw OmnichannelAdapterException::forChannel('whatsapp', "missing {$key} configuration");
        }

        return $value;
    }

    private function configString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string !== '' ? $string : null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function queryValue(array $query, string $dottedKey, string $underscoredKey): ?string
    {
        $value = $query[$dottedKey] ?? $query[$underscoredKey] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function cleanArray(array $values): array
    {
        return array_filter(
            $values,
            static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
        );
    }
}
