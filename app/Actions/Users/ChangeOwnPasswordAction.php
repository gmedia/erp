<?php

namespace App\Actions\Users;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Changes or first sets the signed-in user's password. ChangePasswordRequest has already checked
 * the current one.
 */
class ChangeOwnPasswordAction
{
    public function __construct(private readonly RecordSecurityLogAction $recorder)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    public function execute(User $user, string $password): void
    {
        // Hashed by the model's cast.
        $user->forceFill(['password' => $password])->setRememberToken(Str::random(60));
        $user->save();

        // Keep the caller's own persisted token so this session stays signed in; revoke other devices.
        // Transient tokens (session/actingAs) and non-token contexts have no token id to exclude.
        $currentTokenId = data_get($user->currentAccessToken(), 'id');

        if (is_int($currentTokenId) || (is_string($currentTokenId) && $currentTokenId !== '')) {
            $user->tokens()->whereKeyNot($currentTokenId)->delete();
        }

        $this->recorder->execute(
            SecurityLog::EVENT_PASSWORD_CHANGED,
            userId: $user->id,
            metadata: ['source' => 'self'],
            request: request(),
        );
    }
}
