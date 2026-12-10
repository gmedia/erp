<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PortalAccount;
use App\Models\Supplier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengunci endpoint `/api/portal/v1/*` ke akun portal eksternal (T5B-PR1, #1292).
 *
 * Fail-closed berlapis:
 * 1. Hanya `PortalAccount` dengan token Sanctum asli (bukan sesi web / `TransientToken`).
 * 2. Perusahaan akun wajib `is_active` **dan** `portal_enabled` (gerbang per tenant, bawaan
 *    `false`; setting global tidak dipakai karena tidak ber-`company_id`), akun harus `is_active`.
 * 3. Token wajib ber-ability persis `portal:{portal_type}` — wildcard `*` dan tipe lain ditolak.
 * 4. Parameter middleware opsional `:customer` / `:supplier` wajib cocok dengan tipe akun.
 * 5. `Customer`/`Supplier` tertaut wajib berasal dari `company_id` akun (anti-IDOR lintas tenant).
 *
 * Konteks `(company_id, customer_id | supplier_id)` hanya berasal dari record akun dan ditulis ke
 * `$request->attributes`; nilai `company_id`/`customer_id`/`supplier_id` kiriman klien dibuang.
 */
class EnsureExternalPortalContext
{
    public const ATTRIBUTE = 'portal_account';

    public const PARTY_ATTRIBUTE = 'portal_party_id';

    /** Parameter konteks yang tidak boleh dikendalikan klien. */
    private const LOCKED_KEYS = ['company_id', 'customer_id', 'supplier_id'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $requiredType = null): Response
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof PortalAccount) {
            throw ApiErrorException::translated(403, 'portal.external_account_required', 'portal.external_account_required');
        }

        if (! $this->companyPortalEnabled((int) $user->company_id)) {
            throw ApiErrorException::translated(403, 'portal.disabled', 'portal.disabled');
        }

        if (! $user->is_active) {
            throw ApiErrorException::translated(403, 'portal.account_inactive', 'portal.account_inactive');
        }

        $accessToken = $user->currentAccessToken();

        // Akun portal hanya sah lewat token Sanctum asli; sesi web/TransientToken tidak pernah diterima.
        if ($accessToken::class !== PersonalAccessToken::class) {
            throw ApiErrorException::translated(403, 'portal.external_account_required', 'portal.external_account_required');
        }

        // Ability harus eksplisit: wildcard `*` atau ability tipe lain tidak pernah lolos.
        $abilities = is_array($accessToken->abilities) ? $accessToken->abilities : [];

        if (
            ! in_array($user->tokenAbility(), $abilities, true)
            || in_array('*', $abilities, true)
            || ! $this->tokenBelongsToAccount($accessToken, $user)
        ) {
            throw ApiErrorException::translated(403, 'portal.type_mismatch', 'portal.type_mismatch');
        }

        if ($requiredType !== null && $requiredType !== $user->portal_type) {
            throw ApiErrorException::translated(403, 'portal.type_mismatch', 'portal.type_mismatch');
        }

        $partyId = $this->verifiedPartyId($user);

        $request->headers->remove(CompanyScopeResolver::HEADER);

        foreach (self::LOCKED_KEYS as $key) {
            $request->query->remove($key);
            $request->request->remove($key);

            if ($request->isJson()) {
                $request->json()->remove($key);
            }
        }

        $request->attributes->set(self::ATTRIBUTE, $user);
        $request->attributes->set(self::PARTY_ATTRIBUTE, $partyId);
        $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, (int) $user->company_id);

        return $next($request);
    }

    /**
     * Gerbang portal per perusahaan: perusahaan harus aktif dan portal-nya diaktifkan admin.
     */
    private function companyPortalEnabled(int $companyId): bool
    {
        return Company::query()
            ->whereKey($companyId)
            ->where('is_active', true)
            ->where('portal_enabled', true)
            ->exists();
    }

    /**
     * Token harus benar-benar diterbitkan untuk akun ini (denormalisasi `portal_account_id`).
     */
    private function tokenBelongsToAccount(PersonalAccessToken $token, PortalAccount $account): bool
    {
        $tokenAccountId = $token->getAttribute('portal_account_id');

        return is_numeric($tokenAccountId) && (int) $tokenAccountId === (int) $account->getKey();
    }

    /**
     * Pihak tertaut wajib ada dan berasal dari perusahaan akun; mengembalikan PK pihak.
     */
    private function verifiedPartyId(PortalAccount $account): int
    {
        $companyId = $account->company_id;

        $partyCompanyId = match ($account->portal_type) {
            PortalAccount::TYPE_CUSTOMER => $account->customer_id === null
                ? null
                : Customer::query()->whereKey($account->customer_id)->value('company_id'),
            PortalAccount::TYPE_SUPPLIER => $account->supplier_id === null
                ? null
                : Supplier::query()->whereKey($account->supplier_id)->value('company_id'),
            default => null,
        };

        $partyId = $account->isCustomer() ? $account->customer_id : $account->supplier_id;

        if (
            $partyId === null
            || $partyCompanyId === null
            || (int) $partyCompanyId !== (int) $companyId
        ) {
            throw ApiErrorException::translated(403, 'portal.type_mismatch', 'portal.type_mismatch');
        }

        return (int) $partyId;
    }
}
