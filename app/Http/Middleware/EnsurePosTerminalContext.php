<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\PosTerminal;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mengunci konteks endpoint `/api/pos/v1/*` ke terminal pada token (T6C-POS-PR4, #1248): perusahaan,
 * cabang, dan gudang selalu diambil dari record `PosTerminal`; nilai kiriman klien diabaikan (anti-IDOR).
 */
class EnsurePosTerminalContext
{
    public const ATTRIBUTE = 'pos_terminal';

    /** Parameter konteks yang tidak boleh dikendalikan klien. */
    private const LOCKED_KEYS = ['company_id', 'branch_id', 'warehouse_id'];

    /**
     * Operator masih berizin `pos.operate` dan masih punya akses ke cabang terminal pada perusahaannya.
     */
    public static function userMayOperate(?User $user, PosTerminal $terminal): bool
    {
        if ($user === null || ! ($user->employee?->hasPermission('pos.operate') ?? false)) {
            return false;
        }

        $branchIds = app(BranchScopeResolver::class)->allowedBranchIds($user, (int) $terminal->company_id);

        return in_array((int) $terminal->branch_id, $branchIds, true);
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $accessToken = $user instanceof User ? $user->currentAccessToken() : null;

        if (
            ! $accessToken instanceof PersonalAccessToken
            || ! is_numeric($accessToken->getAttribute('pos_terminal_id'))
            || ! $user->tokenCan('pos:operate')
        ) {
            throw ApiErrorException::translated(403, 'pos.token_scope_restricted', 'pos.token_scope_restricted');
        }

        $terminal = PosTerminal::query()->find($accessToken->getAttribute('pos_terminal_id'));

        if ($terminal === null || ! $terminal->is_active) {
            throw ApiErrorException::translated(403, 'pos.terminal_inactive', 'pos.terminal_inactive');
        }

        if (! self::userMayOperate($user, $terminal)) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        $context = [
            'company_id' => (int) $terminal->company_id,
            'branch_id' => (int) $terminal->branch_id,
            'warehouse_id' => (int) $terminal->warehouse_id,
        ];

        $request->query->replace(array_diff_key($request->query->all(), array_flip(self::LOCKED_KEYS)));
        $request->merge($context);
        $request->attributes->set(self::ATTRIBUTE, $terminal);
        $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, $context['company_id']);

        return $next($request);
    }
}
