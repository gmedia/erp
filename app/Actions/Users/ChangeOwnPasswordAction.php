<?php

namespace App\Actions\Users;

use App\Models\User;

/**
 * Changes or first sets the signed-in user's password. ChangePasswordRequest has already checked
 * the current one.
 */
class ChangeOwnPasswordAction
{
    public function execute(User $user, string $password): void
    {
        // Hashed by the model's cast.
        $user->update(['password' => $password]);
    }
}
