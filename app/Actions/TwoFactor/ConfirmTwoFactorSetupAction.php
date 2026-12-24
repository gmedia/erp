<?php

namespace App\Actions\TwoFactor;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * Turns 2FA on after the user proves the authenticator app produces valid codes.
 */
class ConfirmTwoFactorSetupAction
{
    public function __construct(private readonly TwoFactorAuthenticationProvider $provider)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    /**
     * @return list<string> The recovery codes, to be shown to the user once.
     */
    public function execute(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasConfirmedTwoFactor()) {
                throw ApiErrorException::translated(409, 'two_factor.already_enabled', 'two_factor.already_enabled');
            }

            if ($locked->two_factor_secret === null) {
                throw ApiErrorException::translated(422, 'two_factor.setup_not_started', 'two_factor.setup_not_started');
            }

            $secret = Fortify::currentEncrypter()->decrypt($locked->two_factor_secret);

            if (! $this->provider->verify($secret, $code)) {
                throw ValidationException::withMessages(['code' => __('two_factor.code_invalid')]);
            }

            $locked->forceFill(['two_factor_confirmed_at' => now()])->save();

            return array_values($locked->recoveryCodes());
        });
    }
}
