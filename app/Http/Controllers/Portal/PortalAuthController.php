<?php

namespace App\Http\Controllers\Portal;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalLoginRequest;
use App\Http\Resources\Portal\PortalAccountResource;
use App\Models\Company;
use App\Models\PortalAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Autentikasi portal eksternal pelanggan/vendor (T5B-PR1, #1292).
 *
 * Login menukar `company_code`/`company_id` + email + password menjadi token Sanctum ber-ability
 * tunggal `portal:{portal_type}` dan `portal_account_id` terisi. Gerbang portal bersifat
 * **per perusahaan** (`companies.portal_enabled`, bawaan `false`) + `companies.is_active`;
 * setting global tidak dipakai karena tidak ber-`company_id` dan bisa membuka tenant lain.
 * Kredensial salah dan perusahaan tidak dikenal dijawab seragam 401 agar tidak menjadi oracle
 * enumerasi akun.
 */
class PortalAuthController extends Controller
{
    public function login(PortalLoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        $company = $this->resolveCompany($data);

        if ($company === null) {
            throw ApiErrorException::translated(401, 'portal.invalid_credentials', 'portal.invalid_credentials');
        }

        if (! $company->is_active || ! $company->portal_enabled) {
            throw ApiErrorException::translated(403, 'portal.disabled', 'portal.disabled');
        }

        $account = PortalAccount::query()
            ->where('company_id', $company->id)
            ->where('email', $data['email'])
            ->first();

        if ($account === null || ! Hash::check($data['password'], $account->password)) {
            throw ApiErrorException::translated(401, 'portal.invalid_credentials', 'portal.invalid_credentials');
        }

        if (! $account->is_active) {
            throw ApiErrorException::translated(403, 'portal.account_inactive', 'portal.account_inactive');
        }

        $token = DB::transaction(function () use ($account, $request): array {
            $issued = $account->createToken('portal:' . $account->portal_type, [$account->tokenAbility()]);
            $issued->accessToken->forceFill(['portal_account_id' => $account->id])->save();

            PortalAccount::query()->whereKey($account->id)->update([
                'last_login_at' => now(),
                'last_login_ip' => $request->ip(),
            ]);

            return ['plain' => $issued->plainTextToken, 'account' => $account->refresh()];
        });

        return response()->json([
            'access_token' => $token['plain'],
            'token_type' => 'Bearer',
            'abilities' => [$token['account']->tokenAbility()],
            'account' => new PortalAccountResource(
                $token['account']->load(['company:id,name', 'customer:id,ulid,name', 'supplier:id,ulid,name']),
            ),
        ]);
    }

    public function me(): JsonResponse
    {
        $account = Auth::guard('sanctum')->user();

        if (! $account instanceof PortalAccount) {
            throw ApiErrorException::translated(403, 'portal.external_account_required', 'portal.external_account_required');
        }

        return (new PortalAccountResource(
            $account->load(['company:id,name', 'customer:id,ulid,name', 'supplier:id,ulid,name']),
        ))->response();
    }

    public function logout(): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();
        $token = $user instanceof PortalAccount ? $user->currentAccessToken() : null;

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(null, 204);
    }

    private function portalEnabled(): bool
    {
        return filter_var(Setting::get('portal_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCompany(array $data): ?Company
    {
        $query = Company::query();

        if (isset($data['company_id'])) {
            return $query->whereKey((int) $data['company_id'])->first();
        }

        return $query->where('code', (string) $data['company_code'])->first();
    }
}
