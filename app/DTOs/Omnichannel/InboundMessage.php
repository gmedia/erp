<?php

declare(strict_types=1);

namespace App\DTOs\Omnichannel;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use JsonSerializable;
use Throwable;

/**
 * Pesan masuk yang sudah dinormalisasi dari adapter kanal (WhatsApp/Email).
 *
 * `body` adalah teks operasional apa adanya; pseudonimisasi untuk payload LLM
 * dilakukan oleh InboundMessageService/PiiPseudonymizer sebelum disimpan sebagai
 * metadata `pseudonymized_body`.
 */
readonly class InboundMessage implements JsonSerializable
{
    /**
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?string $externalMessageId,
        public string $contactHandle,
        public ?string $contactName,
        public string $body,
        public array $attachments = [],
        public array $metadata = [],
        public ?CarbonInterface $sentAt = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $externalMessageId = $data['external_message_id']
            ?? $data['externalMessageId']
            ?? $data['message_id']
            ?? $data['message-id']
            ?? null;

        $contactHandle = $data['contact_handle']
            ?? $data['contactHandle']
            ?? $data['sender_handle']
            ?? $data['from']
            ?? '';

        $contactName = $data['contact_name']
            ?? $data['contactName']
            ?? $data['sender_name']
            ?? null;

        $body = $data['body'] ?? '';
        $attachments = $data['attachments'] ?? [];
        $metadata = $data['metadata'] ?? [];

        $normalizedAttachments = [];
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (is_array($attachment)) {
                    /** @var array<string, mixed> $attachment */
                    $normalizedAttachments[] = $attachment;
                } elseif (is_scalar($attachment)) {
                    $normalizedAttachments[] = ['filename' => (string) $attachment];
                }
            }
        }

        $handle = is_scalar($contactHandle) ? trim((string) $contactHandle) : '';
        $email = $data['email'] ?? (str_contains($handle, '@') ? strtolower($handle) : null);
        $phone = $data['phone'] ?? (str_contains($handle, '@') ? null : ($handle !== '' ? $handle : null));

        return new self(
            externalMessageId: is_scalar($externalMessageId) && (string) $externalMessageId !== ''
                ? (string) $externalMessageId
                : null,
            contactHandle: $handle,
            contactName: is_scalar($contactName) && (string) $contactName !== '' ? (string) $contactName : null,
            body: is_scalar($body) ? (string) $body : '',
            attachments: $normalizedAttachments,
            metadata: is_array($metadata) ? $metadata : [],
            sentAt: self::parseSentAt($data['sent_at'] ?? $data['sentAt'] ?? null),
            email: is_scalar($email) && (string) $email !== '' ? strtolower(trim((string) $email)) : null,
            phone: is_scalar($phone) && (string) $phone !== '' ? trim((string) $phone) : null,
        );
    }

    private static function parseSentAt(mixed $value): ?CarbonInterface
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
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'external_message_id' => $this->externalMessageId,
            'contact_handle' => $this->contactHandle,
            'contact_name' => $this->contactName,
            'body' => $this->body,
            'attachments' => $this->attachments,
            'metadata' => $this->metadata,
            'sent_at' => $this->sentAt?->toIso8601String(),
            'email' => $this->email,
            'phone' => $this->phone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
