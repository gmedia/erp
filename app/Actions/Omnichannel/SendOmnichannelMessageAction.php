<?php

declare(strict_types=1);

namespace App\Actions\Omnichannel;

use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mengirim pesan keluar omnichannel melalui adapter kanal lalu menyimpan pesan
 * keluar dan memperbarui `last_message_at` percakapan (T6C-CRM-PR2, #1453).
 *
 * Panggilan adapter dilakukan SEBELUM insert pesan sehingga kegagalan adapter
 * tidak meninggalkan pesan hantu di basis data.
 */
class SendOmnichannelMessageAction
{
    public function __construct(
        private readonly ?OmnichannelAdapterManager $adapters = null,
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
        $channel = OmnichannelChannel::query()->findOrFail($conversation->omnichannel_channel_id);

        $adapter = $manager->forChannel($channel);
        $result = $adapter->sendMessage($channel, $conversation, $body, $attachments);
        $sentAt = $this->resolveSentAt($result['sent_at'] ?? null);
        $externalId = $result['external_message_id'] !== null && $result['external_message_id'] !== ''
            ? $result['external_message_id']
            : null;
        $metadata = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
        $metadata['status'] = $result['status'];

        return DB::transaction(function () use ($conversation, $body, $attachments, $senderName, $externalId, $metadata, $sentAt): OmnichannelMessage {
            $message = OmnichannelMessage::query()->create([
                'omnichannel_conversation_id' => $conversation->id,
                'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                'sender_name' => $senderName,
                'sender_handle' => null,
                'body' => $body,
                'attachments' => $attachments !== [] ? $attachments : null,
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
