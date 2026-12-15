<?php

declare(strict_types=1);

namespace App\Services\Omnichannel\Adapters;

use App\DTOs\Omnichannel\InboundMessage;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Mail\OmnichannelOutboundMail;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Adapter Email omnichannel (T6C-CRM-PR2, #1453) yang netral penyedia.
 *
 * Payload webhook masuk yang didukung adalah bentuk generik (dokumentasi di
 * parseInbound): `from`, `to`, `subject`, `text`/`html`, `message-id`/`message_id`,
 * `attachments`, dan `date`/`timestamp`/`sent_at`. Payload juga boleh membungkus
 * daftar pesan pada key `messages`, `emails`, `data`, atau satu objek `message`.
 * Pengiriman keluar memakai Mailer Laravel sehingga dapat diuji dengan Mail::fake.
 */
class EmailChannelAdapter implements OmnichannelChannelAdapter
{
    public function channelType(): string
    {
        return OmnichannelChannel::TYPE_EMAIL;
    }

    public function verifyWebhook(Request $request, OmnichannelChannel $channel): bool
    {
        $secret = $this->configValue($channel, 'webhook_secret');

        if ($secret !== null) {
            $signature = $request->header('X-Omnichannel-Signature')
                ?? $request->header('X-Webhook-Signature');

            if (! is_string($signature) || $signature === '') {
                return false;
            }

            $provided = str_starts_with($signature, 'sha256=') ? substr($signature, 7) : $signature;
            $expected = hash_hmac('sha256', $request->getContent(), $secret);

            return hash_equals($expected, $provided);
        }

        $token = $this->configValue($channel, 'verify_token');

        // Fail closed: kanal tanpa webhook_secret maupun verify_token tidak pernah
        // menerima webhook. Token query hanya untuk GET verifikasi; POST wajib HMAC
        // bila secret ada, atau token header bila hanya token yang dikonfigurasi (#1489).
        if ($token === null) {
            return false;
        }

        if ($request->isMethod('POST')) {
            $provided = $request->header('X-Omnichannel-Token');

            return is_string($provided) && hash_equals($token, $provided);
        }

        $query = $request->query();
        $provided = $query['token']
            ?? $query['verify_token']
            ?? $request->header('X-Omnichannel-Token');

        return is_string($provided) && hash_equals($token, $provided);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<InboundMessage>
     */
    public function parseInbound(array $payload): array
    {
        $messages = [];

        foreach ($this->extractMessagePayloads($payload) as $item) {
            if (! is_array($item)) {
                continue;
            }

            [$fromEmail, $fromName] = $this->parseAddress($item['from'] ?? $item['sender'] ?? null);

            if ($fromEmail === null) {
                continue;
            }

            $messageId = $this->firstString($item, ['message_id', 'message-id', 'messageId', 'Message-ID', 'Message-Id', 'id']);
            $subject = $this->firstString($item, ['subject', 'title']);
            $text = $this->firstString($item, ['text', 'text_body', 'plain', 'body_text', 'content_text', 'body']);
            $html = $this->firstString($item, ['html', 'html_body', 'body_html', 'content_html']);
            $body = $text;

            if (($body === null || trim($body) === '') && $html !== null) {
                $body = $this->htmlToText($html);
            }

            $body ??= '';
            $to = $this->normalizeAddressList($item['to'] ?? null);
            $cc = $this->normalizeAddressList($item['cc'] ?? null);
            $sentAt = $this->parseTimestamp(
                $item['sent_at'] ?? $item['date'] ?? $item['timestamp'] ?? $item['received_at'] ?? $item['created_at'] ?? null,
            );

            $metadata = $this->cleanArray([
                'provider' => $this->firstString($item, ['provider']) ?? 'email',
                'subject' => $subject,
                'to' => $to !== [] ? $to : null,
                'cc' => $cc !== [] ? $cc : null,
                'message_id' => $messageId,
            ]);

            $messages[] = new InboundMessage(
                externalMessageId: $messageId,
                contactHandle: strtolower($fromEmail),
                contactName: $fromName,
                body: $body,
                attachments: $this->normalizeAttachments($item['attachments'] ?? $item['attachment'] ?? null),
                metadata: $metadata,
                sentAt: $sentAt,
                email: strtolower($fromEmail),
                phone: null,
            );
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
            throw OmnichannelAdapterException::forChannel('email', 'channel is inactive');
        }

        $recipient = trim($conversation->contact_handle);
        if ($recipient === '' || ! str_contains($recipient, '@')) {
            throw OmnichannelAdapterException::forChannel('email', 'conversation has no email contact handle');
        }

        $subject = $this->configValue($channel, 'default_subject')
            ?? $this->configString('omnichannel.email.default_subject')
            ?? 'Omnichannel reply';
        $fromAddress = $this->configValue($channel, 'from_address')
            ?? $this->configValue($channel, 'from_email');
        $fromName = $this->configValue($channel, 'from_name');

        $mail = new OmnichannelOutboundMail(
            mailSubject: $subject,
            bodyText: $body,
            fromAddress: $fromAddress,
            fromName: $fromName,
            attachmentItems: $this->sanitizeAttachments($attachments),
        );

        try {
            Mail::to($recipient)->send($mail);
        } catch (Throwable $e) {
            throw OmnichannelAdapterException::forChannel('email', 'mail transport failed', $e);
        }

        return [
            'external_message_id' => $this->generateMessageId($fromAddress),
            'sent_at' => Carbon::now(),
            'status' => 'sent',
            'metadata' => $this->cleanArray([
                'provider' => 'email',
                'subject' => $subject,
                'to' => $recipient,
            ]),
        ];
    }

    public function testConnection(OmnichannelChannel $channel): bool
    {
        if (! $channel->is_active) {
            return false;
        }

        $credentials = is_array($channel->credentials) ? $channel->credentials : [];
        $config = is_array($channel->config) ? $channel->config : [];

        $hasImap = $this->filledString($credentials['imap_host'] ?? null)
            && $this->filledString($credentials['imap_username'] ?? null);
        $hasSmtp = $this->filledString($credentials['smtp_host'] ?? null)
            || $this->filledString($credentials['smtp_username'] ?? null);
        $hasFrom = $this->filledString($config['from_address'] ?? null)
            || $this->filledString($credentials['from_address'] ?? null)
            || $this->filledString($credentials['from_email'] ?? null);

        return $hasImap || $hasSmtp || $hasFrom;
    }

    /**
     * Whitelist bentuk lampiran email: hanya descriptor disk/path server dan metadata
     * aman. Path/file lokal mentah tanpa disk yang di-resolve server selalu dibuang.
     *
     * @param  array<int, mixed>  $attachments
     * @return list<array<string, mixed>>
     */
    private function sanitizeAttachments(array $attachments): array
    {
        $sanitized = [];

        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $clean = array_intersect_key($attachment, array_flip([
                'disk',
                'path',
                'filename',
                'mime_type',
                'size_bytes',
            ]));

            if (isset($clean['path']) && ! isset($clean['disk'])) {
                unset($clean['path']);
            }

            if ($clean !== []) {
                $sanitized[] = $clean;
            }
        }

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<mixed>
     */
    private function extractMessagePayloads(array $payload): array
    {
        foreach (['messages', 'emails', 'data'] as $key) {
            $candidate = $payload[$key] ?? null;

            if (is_array($candidate) && array_is_list($candidate)) {
                return $candidate;
            }

            if (is_array($candidate) && (isset($candidate['from']) || isset($candidate['sender']))) {
                return [$candidate];
            }
        }

        $message = $payload['message'] ?? null;
        if (is_array($message)) {
            return [$message];
        }

        $nestedPayload = $payload['payload'] ?? null;
        if (is_array($nestedPayload)) {
            return [$nestedPayload];
        }

        return [$payload];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function parseAddress(mixed $value): array
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $first = $value[0] ?? null;

                return $this->parseAddress($first);
            }

            $email = $value['email'] ?? $value['address'] ?? null;
            $name = $value['name'] ?? null;

            if (is_string($email) && $this->looksLikeEmail($email)) {
                return [
                    strtolower(trim($email)),
                    is_string($name) && trim($name) !== '' ? trim($name) : null,
                ];
            }

            return [null, null];
        }

        if (! is_string($value)) {
            return [null, null];
        }

        $raw = trim($value);
        if ($raw === '') {
            return [null, null];
        }

        if (preg_match('/^(.*?)<([^>]+)>\s*$/u', $raw, $matches) === 1) {
            $name = trim($matches[1], " \t\n\r\0\x0B\"'");
            $email = trim($matches[2]);

            if ($this->looksLikeEmail($email)) {
                return [strtolower($email), $name !== '' ? $name : null];
            }
        }

        if ($this->looksLikeEmail($raw)) {
            return [strtolower($raw), null];
        }

        return [null, null];
    }

    /**
     * @return list<string>
     */
    private function normalizeAddressList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $items = is_array($value) ? $value : [$value];
        $addresses = [];

        foreach ($items as $item) {
            if (is_string($item) && str_contains($item, ',') && ! str_contains($item, '<')) {
                foreach (explode(',', $item) as $part) {
                    [$email] = $this->parseAddress($part);
                    if ($email !== null && ! in_array($email, $addresses, true)) {
                        $addresses[] = $email;
                    }
                }

                continue;
            }

            [$email] = $this->parseAddress($item);
            if ($email !== null && ! in_array($email, $addresses, true)) {
                $addresses[] = $email;
            }
        }

        return $addresses;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeAttachments(mixed $attachments): array
    {
        if (! is_array($attachments)) {
            return [];
        }

        $normalized = [];

        foreach ($attachments as $attachment) {
            if (is_string($attachment)) {
                $normalized[] = ['filename' => $attachment];

                continue;
            }

            if (! is_array($attachment)) {
                continue;
            }

            /** @var array<string, mixed> $entry */
            $entry = [];

            foreach ($attachment as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $entry[(string) $key] = $value;
                }
            }

            if (! isset($entry['filename']) && isset($entry['name'])) {
                $entry['filename'] = $entry['name'];
            }

            if (! isset($entry['filename']) && isset($entry['fileName'])) {
                $entry['filename'] = $entry['fileName'];
            }

            if (! isset($entry['mime_type']) && isset($entry['content_type'])) {
                $entry['mime_type'] = $entry['content_type'];
            }

            if (! isset($entry['mime_type']) && isset($entry['contentType'])) {
                $entry['mime_type'] = $entry['contentType'];
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private function htmlToText(string $html): string
    {
        $withBreaks = str_replace(
            ['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'],
            "\n",
            $html,
        );
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function parseTimestamp(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return Carbon::createFromTimestampUTC((int) $value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $keys
     */
    private function firstString(array $item, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $item[$key] ?? null;

            if (is_scalar($value)) {
                $string = trim((string) $value);
                if ($string !== '') {
                    return $string;
                }
            }
        }

        return null;
    }

    private function generateMessageId(?string $fromAddress): string
    {
        $domain = 'omnichannel.local';

        if ($fromAddress !== null && str_contains($fromAddress, '@')) {
            $domain = substr($fromAddress, strpos($fromAddress, '@') + 1);
        }

        return sprintf('<%s@%s>', (string) Str::uuid(), $domain);
    }

    private function configValue(OmnichannelChannel $channel, string $key): ?string
    {
        $credentials = is_array($channel->credentials) ? $channel->credentials : [];
        $config = is_array($channel->config) ? $channel->config : [];
        $value = $credentials[$key] ?? $config[$key] ?? null;

        return $this->filledString($value) ? trim((string) $value) : null;
    }

    private function configString(string $key): ?string
    {
        $value = config($key);

        return $this->filledString($value) ? trim((string) $value) : null;
    }

    private function filledString(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    private function looksLikeEmail(string $value): bool
    {
        return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', trim($value)) === 1;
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
