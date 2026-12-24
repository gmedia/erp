<?php

namespace App\Http\Controllers\Api;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Actions\TwoFactor\ConfirmTwoFactorSetupAction;
use App\Actions\TwoFactor\StartTwoFactorSetupAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\TwoFactor\ConfirmTwoFactorSetupRequest;
use App\Http\Requests\TwoFactor\PasswordProtectedTwoFactorRequest;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/**
 * Self-service 2FA for the signed-in user. Replaces Fortify's /user/two-factor-* routes, which need
 * a session cookie and therefore can't be called with the SPA's Bearer token.
 */
class TwoFactorController extends Controller
{
    public function store(PasswordProtectedTwoFactorRequest $request, StartTwoFactorSetupAction $action): JsonResponse
    {
        return $this->secretResponse($action->execute($request->user()));
    }

    public function confirm(
        ConfirmTwoFactorSetupRequest $request,
        ConfirmTwoFactorSetupAction $action,
        RecordSecurityLogAction $recorder,
    ): JsonResponse {
        $recoveryCodes = $action->execute($request->user(), $request->validated('code'));

        $recorder->execute(SecurityLog::EVENT_TWO_FACTOR_ENABLED, userId: $request->user()->id, request: $request);

        return $this->secretResponse(['recovery_codes' => $recoveryCodes]);
    }

    public function destroy(
        PasswordProtectedTwoFactorRequest $request,
        DisableTwoFactorAuthentication $disable,
        RecordSecurityLogAction $recorder,
    ): JsonResponse {
        $user = $request->user();
        $wasEnabled = $user->hasConfirmedTwoFactor();

        $disable($user);

        if ($wasEnabled) {
            $recorder->execute(SecurityLog::EVENT_TWO_FACTOR_DISABLED, userId: $user->id, request: $request);
        }

        return response()->json(['message' => __('two_factor.disabled')]);
    }

    /**
     * POST, not GET: the password goes in the body.
     */
    public function recoveryCodes(PasswordProtectedTwoFactorRequest $request): JsonResponse
    {
        $user = $this->userWithTwoFactor($request);

        return $this->secretResponse(['recovery_codes' => array_values($user->recoveryCodes())]);
    }

    public function regenerateRecoveryCodes(
        PasswordProtectedTwoFactorRequest $request,
        GenerateNewRecoveryCodes $generate,
    ): JsonResponse {
        $user = $this->userWithTwoFactor($request);
        $generate($user);

        return $this->secretResponse(['recovery_codes' => array_values($user->recoveryCodes())]);
    }

    private function userWithTwoFactor(PasswordProtectedTwoFactorRequest $request): User
    {
        $user = $request->user();

        if (! $user->hasConfirmedTwoFactor()) {
            throw ApiErrorException::translated(422, 'two_factor.not_enabled', 'two_factor.not_enabled');
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function secretResponse(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }
}
