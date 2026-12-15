<?php

declare(strict_types=1);

namespace App\Actions\Omnichannel;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Http\Requests\Crm\SendOmnichannelMessageRequest;
use App\Models\ChunkedUpload;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Models\User;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use App\Services\Omnichannel\PiiPseudonymizer;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Mengirim pesan keluar omnichannel melalui adapter kanal lalu menyimpan pesan
 * keluar dan memperbarui `last_message_at` percakapan (T6C-CRM-PR2, #1453).
 *
 * Lampiran dari API hanya berupa token chunk upload `omnichannel_attachment`;
 * berkas dipromosikan di dalam transaksi bisnis yang sama lalu diwakili descriptor
 * disk/path yang sudah di-resolve server. Kegagalan adapter atau penyimpanan
 * me-rollback token dan tidak meninggalkan pesan hantu (#1489).
 */
class SendOmnichannelMessageAction
{
    public const ATTACHMENT_PURPOSE = SendOmnichannelMessageRequest::UPLOAD_PURPOSE;

    public function __construct(
        private readonly ?OmnichannelAdapterManager $adapters = null,
        private readonly ?PromoteChunkedUploadAction $promoteUpload = null,
        private readonly ?PiiPseudonymizer $pseudonymizer = null,
    ) {}

    /**
     * @param  array<int, mixed>  $attachments
     */
    public function execute(
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
        ?string $senderName = null,
    ): OmnichannelMessage {
        $manager = $this->adapters ?? app(OmnichannelAdapterManager::class);
        $promote = $this->promoteUpload ?? app(PromoteChunkedUploadAction::class);
        $pseudonymizer = $this->pseudonymizer ?? app(PiiPseudonymizer::class);
        $channel = OmnichannelChannel::query()->findOrFail($conversation->omnichannel_channel_id);

        return DB::transaction(function () use (
            $manager,
            $promote,
            $pseudonymizer,
            $channel,
            $conversation,
            $body,
            $attachments,
            $senderName,
        ): OmnichannelMessage {
            $prepared = $this->prepareAttachments($attachments, $promote);
            $adapter = $manager->forChannel($channel);
            $result = $adapter->sendMessage($channel, $conversation, $body, $prepared['adapter']);
            $sentAt = $this->resolveSentAt($result['sent_at'] ?? null);
            $externalId = $result['external_message_id'] !== null && $result['external_message_id'] !== ''
                ? $result['external_message_id']
                : null;
            $metadata = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
            $metadata = $pseudonymizer->pseudonymizeArray($metadata, 'conversation:' . $conversation->ulid);
            $metadata['status'] = $result['status'];

            $message = OmnichannelMessage::query()->create([
                'omnichannel_conversation_id' => $conversation->id,
                'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                'sender_name' => $senderName,
                'sender_handle' => null,
                'body' => $body,
                'attachments' => $prepared['stored'] !== [] ? $prepared['stored'] : null,
                'external_message_id' => $externalId,
                'metadata' => $metadata,
                'pii_redacted' => false,
                'sent_at' => $sentAt,
            ]);

            $locked = OmnichannelConversation::query()
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->first();

            if ($locked instanceof OmnichannelConversation) {
                $locked->last_message_at = $sentAt;
                $locked->save();
            } else {
                $conversation->last_message_at = $sentAt;
                $conversation->save();
            }

            return $message;
        });
    }

    /**
     * @param  array<int, mixed>  $attachments
     */
    public function handle(
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
        ?string $senderName = null,
    ): OmnichannelMessage {
        return $this->execute($conversation, $body, $attachments, $senderName);
    }

    /**
     * @param  array<int, mixed>  $attachments
     */
    public function send(
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
        ?string $senderName = null,
    ): OmnichannelMessage {
        return $this->execute($conversation, $body, $attachments, $senderName);
    }

    /**
     * @param  array<int, mixed>  $attachments
     */
    public function sendMessage(
        OmnichannelConversation $conversation,
        string $body,
        array $attachments = [],
        ?string $senderName = null,
    ): OmnichannelMessage {
        return $this->execute($conversation, $body, $attachments, $senderName);
    }

    /**
     * @param  array<int, mixed>  $attachments
     * @return array{adapter: list<array<string, mixed>>, stored: list<array<string, mixed>>}
     */
    private function prepareAttachments(array $attachments, PromoteChunkedUploadAction $promote): array
    {
        $adapterItems = [];
        $storedItems = [];

        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $uploadId = $attachment['upload_id'] ?? null;

            if (is_string($uploadId) && $uploadId !== '') {
                $upload = $this->resolveUpload($uploadId);
                $path = $promote->execute($uploadId, self::ATTACHMENT_PURPOSE);
                $filename = (string) $upload->original_name;
                $mimeType = is_string($upload->mime_type) && $upload->mime_type !== ''
                    ? $upload->mime_type
                    : 'application/octet-stream';
                $sizeBytes = (int) $upload->total_size;

                $adapterItems[] = [
                    'disk' => PromoteChunkedUploadAction::diskFor(self::ATTACHMENT_PURPOSE),
                    'path' => $path,
                    'filename' => $filename,
                    'mime_type' => $mimeType,
                    'size_bytes' => $sizeBytes,
                ];

                $storedItems[] = [
                    'filename' => $filename,
                    'mime_type' => $mimeType,
                    'size_bytes' => $sizeBytes,
                ];

                continue;
            }

            // Kompatibilitas internal (mis. adapter palsu/legacy media id): buang
            // kunci path/file agar berkas lokal tidak pernah diteruskan ke adapter.
            $safe = array_diff_key($attachment, ['path' => true, 'file' => true]);

            if ($safe === []) {
                continue;
            }

            $adapterItems[] = $safe;
            $storedItems[] = $safe;
        }

        return ['adapter' => $adapterItems, 'stored' => $storedItems];
    }

    private function resolveUpload(string $uploadId): ChunkedUpload
    {
        $upload = ChunkedUpload::query()->find($uploadId);

        if (
            $upload === null
            || $upload->purpose !== self::ATTACHMENT_PURPOSE
            || $upload->status !== ChunkedUpload::STATUS_COMPLETED
            || $upload->used_at !== null
            || $upload->expires_at->isPast()
        ) {
            throw new InvalidArgumentException('Invalid attachment upload token.');
        }

        $authenticated = Auth::guard('sanctum')->user() ?? Auth::user();

        if (
            $authenticated instanceof User
            && $upload->user_id !== null
            && (int) $upload->user_id !== (int) $authenticated->getKey()
        ) {
            throw new InvalidArgumentException('Invalid attachment upload token.');
        }

        return $upload;
    }

    private function resolveSentAt(mixed $value): Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse($value);
            } catch (Throwable) {
                return Carbon::now();
            }
        }

        return Carbon::now();
    }
}
