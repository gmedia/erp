<?php

declare(strict_types=1);

namespace App\Services\Omnichannel;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\DTOs\Omnichannel\InboundMessage;
use App\Models\Branch;
use App\Models\CrmLead;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Ingest pesan masuk omnichannel secara idempoten (T6C-CRM-PR2, #1453).
 *
 * - Idempotensi: `external_message_id` unik per percakapan; duplikat mengembalikan
 *   pesan yang sudah ada tanpa menambah unread_count.
 * - Percakapan dicari/dibuat berdasarkan kanal + contact_handle dalam scope
 *   perusahaan/cabang kanal.
 * - Prospek CRM di-link otomatis bila email/telepon cocok unik dalam scope;
 *   bila tidak ada, prospek baru dibuat dengan nomor `LEAD-YYYY-NNNNNN`.
 * - Body asli tetap disimpan sebagai data operasional; payload LLM
 *   (`metadata.pseudonymized_body`) dipseudonimkan dan `pii_redacted` ditandai
 *   true bila ada PII yang diubah.
 */
class InboundMessageService
{
    private const LEAD_DOCUMENT_TYPE = 'crm_lead';

    private const LEAD_PREFIX = 'LEAD';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PiiPseudonymizer $pseudonymizer,
        private readonly ?OmnichannelAdapterManager $adapters = null,
    ) {}

    /**
     * @param  InboundMessage|array<string, mixed>  $message
     */
    public function ingest(OmnichannelChannel $channel, InboundMessage|array $message): OmnichannelMessage
    {
        $normalized = $message instanceof InboundMessage ? $message : InboundMessage::fromArray($message);

        if (trim($normalized->contactHandle) === '') {
            throw new InvalidArgumentException('Inbound message contact handle is required.');
        }

        return TransactionRetrier::run(
            fn (): OmnichannelMessage => $this->ingestWithinTransaction($channel, $normalized),
            'concurrency.conflict',
        );
    }

    /**
     * Parse payload webhook mentah memakai adapter kanal lalu ingest semua pesannya.
     *
     * @param  array<string, mixed>  $payload
     * @return list<OmnichannelMessage>
     */
    public function ingestPayload(OmnichannelChannel $channel, array $payload): array
    {
        $manager = $this->adapters ?? app(OmnichannelAdapterManager::class);
        $adapter = $manager->forChannel($channel);

        return $this->ingestMany($channel, $adapter->parseInbound($payload));
    }

    /**
     * @param  iterable<InboundMessage|array<string, mixed>>  $messages
     * @return list<OmnichannelMessage>
     */
    public function ingestMany(OmnichannelChannel $channel, iterable $messages): array
    {
        $results = [];

        foreach ($messages as $message) {
            $results[] = $this->ingest($channel, $message);
        }

        return $results;
    }

    private function ingestWithinTransaction(OmnichannelChannel $channel, InboundMessage $message): OmnichannelMessage
    {
        $contactHandle = $this->normalizeContactHandle($channel, $message->contactHandle);
        $conversation = $this->findOrCreateConversation($channel, $contactHandle, $message->contactName);

        $externalId = $message->externalMessageId;

        if ($externalId !== null && $externalId !== '') {
            $existing = OmnichannelMessage::query()
                ->where('omnichannel_conversation_id', $conversation->id)
                ->where('external_message_id', $externalId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        if ($conversation->crm_lead_id === null) {
            $lead = $this->resolveOrCreateLead($channel, $conversation, $message);

            if ($lead !== null) {
                $conversation->crm_lead_id = $lead->id;
            }
        }

        $sentAt = $message->sentAt !== null ? Carbon::instance($message->sentAt) : Carbon::now();
        $scope = 'conversation:' . $conversation->ulid;
        $pseudonymizedBody = $this->pseudonymizer->pseudonymize(
            $message->body,
            $scope,
            $message->contactName !== null ? [$message->contactName] : [],
        );

        $originalMetadata = $message->metadata;
        $redactedMetadata = $this->pseudonymizer->pseudonymizeArray(
            $originalMetadata,
            $scope,
            $message->contactName !== null ? [$message->contactName] : [],
        );
        $metadata = $redactedMetadata;
        $metadata['pseudonymized_body'] = $pseudonymizedBody;
        $piiRedacted = $pseudonymizedBody !== $message->body || $redactedMetadata !== $originalMetadata;

        try {
            $stored = OmnichannelMessage::query()->create([
                'omnichannel_conversation_id' => $conversation->id,
                'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                'sender_name' => $message->contactName,
                'sender_handle' => $contactHandle,
                'body' => $message->body,
                'attachments' => $message->attachments !== [] ? $message->attachments : null,
                'external_message_id' => $externalId,
                'metadata' => $metadata,
                'pii_redacted' => $piiRedacted,
                'sent_at' => $sentAt,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($externalId !== null && $externalId !== '') {
                $existing = OmnichannelMessage::query()
                    ->where('omnichannel_conversation_id', $conversation->id)
                    ->where('external_message_id', $externalId)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }

        $conversation->unread_count = ((int) $conversation->unread_count) + 1;

        if ($conversation->last_message_at === null || $sentAt->greaterThan($conversation->last_message_at)) {
            $conversation->last_message_at = $sentAt;
        }

        if ($conversation->contact_name === null && $message->contactName !== null) {
            $conversation->contact_name = $message->contactName;
        }

        $conversation->save();

        return $stored;
    }

    private function findOrCreateConversation(
        OmnichannelChannel $channel,
        string $contactHandle,
        ?string $contactName,
    ): OmnichannelConversation {
        $conversation = OmnichannelConversation::query()
            ->where('omnichannel_channel_id', $channel->id)
            ->where('contact_handle', $contactHandle)
            ->lockForUpdate()
            ->first();

        if ($conversation === null) {
            try {
                $conversation = OmnichannelConversation::query()->create([
                    'company_id' => $channel->company_id,
                    'branch_id' => $channel->branch_id,
                    'omnichannel_channel_id' => $channel->id,
                    'contact_name' => $contactName,
                    'contact_handle' => $contactHandle,
                    'status' => OmnichannelConversation::STATUS_OPEN,
                    'unread_count' => 0,
                ]);
            } catch (UniqueConstraintViolationException) {
                $conversation = OmnichannelConversation::query()
                    ->where('omnichannel_channel_id', $channel->id)
                    ->where('contact_handle', $contactHandle)
                    ->firstOrFail();
            }
        } elseif ($conversation->contact_name === null && $contactName !== null) {
            $conversation->contact_name = $contactName;
            $conversation->save();
        }

        return $conversation;
    }

    private function resolveOrCreateLead(
        OmnichannelChannel $channel,
        OmnichannelConversation $conversation,
        InboundMessage $message,
    ): ?CrmLead {
        $email = $message->email;

        if ($email === null && str_contains($conversation->contact_handle, '@')) {
            $email = strtolower(trim($conversation->contact_handle));
        }

        if ($email === null && is_string($message->metadata['email'] ?? null)) {
            $email = strtolower(trim($message->metadata['email']));
        }

        $phone = $message->phone;

        if ($phone === null && ! str_contains($conversation->contact_handle, '@')) {
            $phone = trim($conversation->contact_handle);
        }

        if ($phone === null && is_string($message->metadata['phone'] ?? null)) {
            $phone = trim($message->metadata['phone']);
        }

        $lead = $this->findUniqueLeadByEmail($channel, $email)
            ?? $this->findUniqueLeadByPhone($channel, $phone);

        if ($lead !== null) {
            return $lead;
        }

        return $this->createLead($channel, $conversation, $message, $email, $phone);
    }

    private function findUniqueLeadByEmail(OmnichannelChannel $channel, ?string $email): ?CrmLead
    {
        if ($email === null || trim($email) === '') {
            return null;
        }

        $matches = $this->scopedLeadQuery($channel)
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function findUniqueLeadByPhone(OmnichannelChannel $channel, ?string $phone): ?CrmLead
    {
        $normalized = $this->normalizePhoneDigits($phone);

        if ($normalized === '') {
            return null;
        }

        $matches = $this->scopedLeadQuery($channel)
            ->whereNotNull('phone')
            ->get()
            ->filter(fn (CrmLead $lead): bool => $this->normalizePhoneDigits($lead->phone) === $normalized)
            ->values();

        if ($matches->count() !== 1) {
            return null;
        }

        $lead = $matches->first();

        return $lead instanceof CrmLead ? $lead : null;
    }

    /**
     * @return Builder<CrmLead>
     */
    private function scopedLeadQuery(OmnichannelChannel $channel): Builder
    {
        $query = CrmLead::query();
        CompanyQueryScope::apply($query, $channel->company_id);

        if ($channel->branch_id !== null) {
            $query->where('branch_id', $channel->branch_id);
        }

        return $query;
    }

    private function createLead(
        OmnichannelChannel $channel,
        OmnichannelConversation $conversation,
        InboundMessage $message,
        ?string $email,
        ?string $phone,
    ): ?CrmLead {
        $branchId = $this->resolveBranchId($channel);

        if ($branchId === null) {
            return null;
        }

        $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');
        $companyId = $channel->company_id ?? (is_numeric($branchCompanyId) ? (int) $branchCompanyId : null);
        $now = Carbon::now();

        $leadNumber = $this->numbers->execute(
            documentType: self::LEAD_DOCUMENT_TYPE,
            prefix: self::LEAD_PREFIX,
            branchId: $branchId,
            date: $now,
            companyId: $companyId,
            existingModel: CrmLead::class,
            numberColumn: 'lead_number',
        );

        $contactName = $this->truncate($message->contactName ?: $conversation->contact_handle, 255);
        $companyName = $this->truncate(
            is_string($message->metadata['company_name'] ?? null) && trim($message->metadata['company_name']) !== ''
                ? trim($message->metadata['company_name'])
                : $contactName,
            255,
        );

        $source = match ($channel->channel_type) {
            OmnichannelChannel::TYPE_WHATSAPP => CrmLead::SOURCE_WHATSAPP,
            OmnichannelChannel::TYPE_EMAIL => CrmLead::SOURCE_EMAIL,
            default => CrmLead::SOURCE_OMNICHANNEL,
        };

        return CrmLead::query()->create([
            'lead_number' => $leadNumber,
            'branch_id' => $branchId,
            'company_id' => $companyId,
            'owner_id' => null,
            'source' => $source,
            'company_name' => $companyName,
            'contact_name' => $contactName,
            'email' => $email !== null && trim($email) !== '' ? $this->truncate(strtolower(trim($email)), 255) : null,
            'phone' => $phone !== null && trim($phone) !== '' ? $this->truncate(trim($phone), 50) : null,
            'address' => null,
            'estimated_value' => 0,
            'currency' => 'IDR',
            'status' => CrmLead::STATUS_NEW,
            'notes' => null,
            'created_by' => null,
        ]);
    }

    private function resolveBranchId(OmnichannelChannel $channel): ?int
    {
        if ($channel->branch_id !== null) {
            return (int) $channel->branch_id;
        }

        $query = Branch::query();

        if ($channel->company_id !== null) {
            $query->where('company_id', $channel->company_id);
        }

        $branchId = $query->orderBy('id')->value('id');

        return is_numeric($branchId) ? (int) $branchId : null;
    }

    private function normalizeContactHandle(OmnichannelChannel $channel, string $handle): string
    {
        $trimmed = trim($handle);

        if ($channel->channel_type === OmnichannelChannel::TYPE_EMAIL || str_contains($trimmed, '@')) {
            return strtolower($trimmed);
        }

        return $trimmed;
    }

    private function normalizePhoneDigits(?string $phone): string
    {
        if ($phone === null) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62' . $digits;
        }

        return $digits;
    }

    private function truncate(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
