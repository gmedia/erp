<?php

namespace App\Actions\TwoFactor;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

/**
 * Creates a new, still unconfirmed TOTP secret. Login keeps working without a code until
 * ConfirmTwoFactorSetupAction accepts one.
 */
class StartTwoFactorSetupAction
{
    public function __construct(private readonly EnableTwoFactorAuthentication $enable)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    /**
     * @return array{qr_code_svg: string, secret_key: string}
     */
    public function execute(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasConfirmedTwoFactor()) {
                throw ApiErrorException::translated(409, 'two_factor.already_enabled', 'two_factor.already_enabled');
            }

            $locked->forceFill(['two_factor_confirmed_at' => null]);
            ($this->enable)($locked, true);

            return [
                'qr_code_svg' => $locked->twoFactorQrCodeSvg(),
                'secret_key' => Fortify::currentEncrypter()->decrypt($locked->two_factor_secret),
            ];
        });
    }
}
