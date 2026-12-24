<?php

namespace App\Actions\TwoFactor;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * Checks the second factor of a user with confirmed 2FA: a TOTP code, or a recovery code that is
 * removed in the same transaction it is matched in.
 */
class VerifyTwoFactorCredentialAction
{
    public const FACTOR_TOTP = 'totp';

    public const FACTOR_RECOVERY_CODE = 'recovery_code';

    public function __construct(private readonly TwoFactorAuthenticationProvider $provider)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    /**
     * @return self::FACTOR_*|null The factor that was accepted, or null when it was rejected.
     */
    public function execute(User $user, ?string $code, ?string $recoveryCode): ?string
    {
        if (! $user->hasConfirmedTwoFactor()) {
            return null;
        }

        if ($recoveryCode !== null && $recoveryCode !== '') {
            return $this->consumeRecoveryCode($user, $recoveryCode) ? self::FACTOR_RECOVERY_CODE : null;
        }

        if ($code === null || $code === '') {
            return null;
        }

        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);

        return $this->provider->verify($secret, $code) ? self::FACTOR_TOTP : null;
    }

    /**
     * The row lock makes a second request with the same code wait, then read the shortened list.
     */
    private function consumeRecoveryCode(User $user, string $recoveryCode): bool
    {
        return DB::transaction(function () use ($user, $recoveryCode): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasConfirmedTwoFactor()) {
                return false;
            }

            $codes = $locked->recoveryCodes();
            $remaining = array_values(array_filter(
                $codes,
                fn (string $stored): bool => ! hash_equals($stored, $recoveryCode),
            ));

            if (count($remaining) === count($codes)) {
                return false;
            }

            $locked->forceFill([
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($remaining)),
            ])->save();

            return true;
        });
    }
}
