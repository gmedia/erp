<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\AssistantConversationFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string|null $title
 * @property string $locale
 * @property array<string, mixed>|null $page_context
 * @property Carbon|null $last_message_at
 * @property Carbon|null $content_purged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User $user
 * @property-read Collection<int, AssistantMessage> $messages
 *
 * @mixin \Eloquent
 */
class AssistantConversation extends Model
{
    /** @use HasFactory<AssistantConversationFactory> */
    use HasFactory, HasPublicUlid, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'user_id',
        'title',
        'locale',
        'page_context',
        'last_message_at',
        'content_purged_at',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AssistantMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_context' => 'array',
            'last_message_at' => 'datetime',
            'content_purged_at' => 'datetime',
        ];
    }
}
