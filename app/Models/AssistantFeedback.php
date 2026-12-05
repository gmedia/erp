<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Penilaian pengguna terhadap satu jawaban Asisten. `rating`: -1 atau 1.
 * Satu pengguna hanya boleh menilai satu pesan (unique message_id, user_id).
 *
 * @property int $id
 * @property int $message_id
 * @property int $user_id
 * @property int $rating
 * @property string|null $comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssistantMessage $message
 * @property-read User $user
 *
 * @mixin \Eloquent
 */
class AssistantFeedback extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'message_id',
        'user_id',
        'rating',
        'comment',
    ];

    /**
     * @return BelongsTo<AssistantMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'message_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }
}
