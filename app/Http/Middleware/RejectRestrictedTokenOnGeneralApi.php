<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorException;
use App\Models\ChunkedUpload;
use App\Models\PortalAccount;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolasi keras token aplikasi kasir (T6C-POS-PR4, #1248) dan token portal eksternal (T5B-PR1, #1292).
 *
 * - Token terikat terminal (`pos_terminal_id`) atau ber-ability terbatas `pos:operate` hanya boleh
 *   memakai `/api/pos/v1/*` serta unggah chunk khusus `purpose = pos_payment_proof`; selain itu
 *   403 `pos.token_scope_restricted`.
 * - Akun portal (`PortalAccount`) atau token ber-ability `portal:customer`/`portal:supplier` hanya
 *   boleh memakai `/api/portal/v1/*`; selain itu 403 `portal.token_scope_restricted`.
 * - Sesi SPA (TransientToken) dan token umum `['*']` tanpa terminal tidak terpengaruh.
 */
class RejectRestrictedTokenOnGeneralApi
{
    public const UPLOAD_PURPOSE = 'pos_payment_proof';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user instanceof PortalAccount) {
            if ($this->isPortalPath($request)) {
                return $next($request);
            }

            throw ApiErrorException::translated(403, 'portal.token_scope_restricted', 'portal.token_scope_restricted');
        }

        $accessToken = $user instanceof User ? $user->currentAccessToken() : null;

        if (! $accessToken instanceof PersonalAccessToken) {
            return $next($request);
        }

        if ($this->isPortalRestricted($accessToken) && ! $this->isPortalPath($request)) {
            throw ApiErrorException::translated(403, 'portal.token_scope_restricted', 'portal.token_scope_restricted');
        }

        if (! $this->isPosRestricted($accessToken)) {
            return $next($request);
        }

        if ($request->is('api/pos/v1', 'api/pos/v1/*') || $this->isAllowedUpload($request, $user)) {
            return $next($request);
        }

        throw ApiErrorException::translated(403, 'pos.token_scope_restricted', 'pos.token_scope_restricted');
    }

    private function isPortalPath(Request $request): bool
    {
        return $request->is('api/portal/v1', 'api/portal/v1/*');
    }

    /**
     * Token yang diterbitkan untuk portal: ditandai `portal_account_id` atau ber-ability portal eksplisit.
     * Wildcard `*` milik pengguna internal tidak dianggap token portal.
     */
    private function isPortalRestricted(PersonalAccessToken $token): bool
    {
        if (is_numeric($token->getAttribute('portal_account_id'))) {
            return true;
        }

        $abilities = is_array($token->abilities) ? $token->abilities : [];

        return in_array('portal:' . PortalAccount::TYPE_CUSTOMER, $abilities, true)
            || in_array('portal:' . PortalAccount::TYPE_SUPPLIER, $abilities, true);
    }

    private function isPosRestricted(PersonalAccessToken $token): bool
    {
        return is_numeric($token->getAttribute('pos_terminal_id'))
            || ($token->can('pos:operate') && ! $token->can('*'));
    }

    private function isAllowedUpload(Request $request, User $user): bool
    {
        if ($request->is('api/uploads')) {
            return $request->isMethod('POST') && $request->input('purpose') === self::UPLOAD_PURPOSE;
        }

        if (! $request->is('api/uploads/*')) {
            return false;
        }

        $upload = $request->route('upload');

        if ($upload instanceof ChunkedUpload) {
            return $upload->user_id === $user->id && $upload->purpose === self::UPLOAD_PURPOSE;
        }

        if (! is_string($upload) || $upload === '') {
            return false;
        }

        return ChunkedUpload::query()
            ->whereKey($upload)
            ->where('user_id', $user->id)
            ->where('purpose', self::UPLOAD_PURPOSE)
            ->exists();
    }
}
