<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\AssistantMessageFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $conversation_id
 * @property int $user_id
 * @property string $role
 * @property string|null $content
 * @property string $status
 * @property string|null $finish_reason
 * @property string|null $error_code
 * @property array<int, array<string, mixed>>|null $draft_actions
 * @property int $tokens_in
 * @property int $tokens_out
 * @property bool $tokens_estimated
 * @property string|null $model
 * @property int|null $latency_ms
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssistantConversation $conversation
 * @property-read User $user
 * @property-read Collection<int, AssistantToolCall> $toolCalls
 * @property-read Collection<int, AssistantFeedback> $feedback
 *
 * @mixin \Eloquent
 */
class AssistantMessage extends Model
{
    /** @use HasFactory<AssistantMessageFactory> */
    use HasFactory, HasPublicUlid;

    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'conversation_id',
        'user_id',
        'role',
        'content',
        'status',
        'finish_reason',
        'error_code',
        'draft_actions',
        'tokens_in',
        'tokens_out',
        'tokens_estimated',
        'model',
        'latency_ms',
    ];

    /**
     * @return BelongsTo<AssistantConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AssistantToolCall, $this>
     */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(AssistantToolCall::class, 'message_id');
    }

    /**
     * @return HasMany<AssistantFeedback, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(AssistantFeedback::class, 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
            'tokens_estimated' => 'boolean',
            'latency_ms' => 'integer',
            'draft_actions' => 'array',
        ];
    }
}
