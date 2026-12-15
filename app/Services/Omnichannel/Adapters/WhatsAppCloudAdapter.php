<?php

declare(strict_types=1);

namespace App\Services\Omnichannel\Adapters;

use App\DTOs\Omnichannel\InboundMessage;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Adapter WhatsApp Cloud API (Graph API) untuk omnichannel CRM (T6C-CRM-PR2, #1453).
 *
 * - Verifikasi webhook GET: hub.mode/hub.verify_token/hub.challenge terhadap config kanal.
 * - Verifikasi POST: tanda tangan X-Hub-Signature-256 bila `app_secret` dikonfigurasi.
 * - Parsing pesan masuk: contacts/messages, teks + metadata media, id eksternal, timestamp.
 * - Pengiriman keluar: POST /{api_version}/{phone_number_id}/messages.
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
        $query = $request->query();
        $mode = $this->queryValue($query, 'hub.mode', 'hub_mode');

        if ($mode !== null) {
            if ($mode !== 'subscribe') {
                return false;
            }

            $token = $this->queryValue($query, 'hub.verify_token', 'hub_verify_token');
            $configured = $this->configValue($channel, 'verify_token');

            return $token !== null
                && $configured !== null
                && hash_equals($configured, $token);
        }

        $secret = $this->configValue($channel, 'app_secret');

        if ($secret !== null) {
            $signature = $request->header('X-Hub-Signature-256');

            if (! is_string($signature) || $signature === '') {
                return false;
            }

            $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

            return hash_equals($expected, $signature);
        }

        $token = $this->queryValue($query, 'hub.verify_token', 'hub_verify_token');
        if ($token !== null) {
            $configured = $this->configValue($channel, 'verify_token');

            return $configured !== null && hash_equals($configured, $token);
        }

        return true;
    }

    /**
     * Nilai hub.challenge untuk GET verification yang valid; null bila tidak valid.
     */
    public function webhookChallenge(Request $request, OmnichannelChannel $channel): ?string
    {
        if (! $this->verifyWebhook($request, $channel)) {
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
        $baseUrl = rtrim(
            $this->configValue($channel, 'base_url')
            ?? $this->configString('omnichannel.whatsapp.base_url')
            ?? self::DEFAULT_BASE_URL,
            '/',
        );

        $recipient = trim($conversation->contact_handle);
        if ($recipient === '') {
            throw OmnichannelAdapterException::forChannel('whatsapp', 'conversation has no contact handle');
        }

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
        $baseUrl = rtrim(
            $this->configValue($channel, 'base_url')
            ?? $this->configString('omnichannel.whatsapp.base_url')
            ?? self::DEFAULT_BASE_URL,
            '/',
        );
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
