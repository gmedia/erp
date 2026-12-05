<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Agregasi pemakaian Asisten per pengguna per hari (satu baris per user & date).
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $date
 * @property int $requests
 * @property int $tokens_in
 * @property int $tokens_out
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 *
 * @mixin \Eloquent
 */
class AssistantUsageDaily extends Model
{
    protected $table = 'assistant_usage_daily';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'date',
        'requests',
        'tokens_in',
        'tokens_out',
    ];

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
            'date' => 'date',
            'requests' => 'integer',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
        ];
    }
}
