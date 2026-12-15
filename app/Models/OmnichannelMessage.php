<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pesan omnichannel (T6C-PR1, #1452): satu pesan masuk (inbound) atau keluar (outbound)
 * dalam sebuah percakapan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $omnichannel_conversation_id
 * @property string $direction
 * @property string|null $sender_name
 * @property string|null $sender_handle
 * @property string $body
 * @property array<int, mixed>|null $attachments
 * @property string|null $external_message_id
 * @property array<string, mixed>|null $metadata
 * @property bool $pii_redacted
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OmnichannelConversation $conversation
 *
 * @method static \Database\Factories\OmnichannelMessageFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OmnichannelMessage extends Model
{
    use HasFactory, HasPublicUlid;

    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_OUTBOUND = 'outbound';

    /**
     * @var list<string>
     */
    public const DIRECTIONS = [
        self::DIRECTION_INBOUND,
        self::DIRECTION_OUTBOUND,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'omnichannel_conversation_id',
        'direction',
        'sender_name',
        'sender_handle',
        'body',
        'attachments',
        'external_message_id',
        'metadata',
        'pii_redacted',
        'sent_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'omnichannel_conversation_id' => 'integer',
        'attachments' => 'array',
        'metadata' => 'array',
        'pii_redacted' => 'boolean',
        'sent_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<OmnichannelConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(OmnichannelConversation::class, 'omnichannel_conversation_id');
    }
}
