<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Sesi handshake PKCE aplikasi kasir (T6C-POS-PR1, #1244). Internal: tanpa ULID publik dan tidak
 * pernah menyimpan `code_verifier`. Baris kedaluwarsa dipangkas harian via `model:prune`.
 *
 * @property int $id
 * @property string $auth_id
 * @property string $code_challenge
 * @property string $code_challenge_method
 * @property string $state
 * @property string $redirect_uri
 * @property string|null $code_hash
 * @property int|null $user_id
 * @property int|null $pos_terminal_id
 * @property Carbon|null $code_expires_at
 * @property Carbon|null $claimed_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosAuthSession extends Model
{
    use Prunable;

    /** Usia minimum (jam) sejak kedaluwarsa sebelum sesi dipangkas. */
    public const PRUNE_AFTER_HOURS = 24;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'auth_id',
        'code_challenge',
        'code_challenge_method',
        'state',
        'redirect_uri',
        'code_hash',
        'user_id',
        'pos_terminal_id',
        'code_expires_at',
        'claimed_at',
        'expires_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'code_hash',
    ];

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subHours(self::PRUNE_AFTER_HOURS));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function posTerminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class);
    }

    protected function casts(): array
    {
        return [
            'code_expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
