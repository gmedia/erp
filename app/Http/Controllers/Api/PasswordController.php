<?php

namespace App\Http\Controllers\Api;

use App\Actions\Users\ChangeOwnPasswordAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use Illuminate\Http\JsonResponse;

/**
 * Replaces Fortify's PUT /user/password, which needs a session cookie and therefore can't be called
 * with the SPA's Bearer token.
 */
class PasswordController extends Controller
{
    public function update(ChangePasswordRequest $request, ChangeOwnPasswordAction $action): JsonResponse
    {
        $action->execute($request->user(), $request->validated('password'));

        return response()->json(['message' => __('social_auth_api.password_set')]);
    }
}
