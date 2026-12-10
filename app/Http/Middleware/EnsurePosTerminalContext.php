<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\PortalAccount;
use App\Models\PosTerminal;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
     * Pemeriksaan ketat (fail-closed) untuk operasi terminal POS. Berbeda dari helper scope non-strict,
     * helper ini TIDAK pernah jatuh ke perusahaan default: pegawai yang sudah diterminasi, tidak punya
     * employment aktif, atau tidak terikat cabang terminal selalu ditolak walau punya izin fitur.
     */
    public static function userHasTerminalPermission(?User $user, PosTerminal $terminal, string $permission): bool
    {
        $employee = $user?->employee;

        if ($employee === null || ! $employee->hasPermission($permission)) {
            return false;
        }

        $employment = $employee->currentEmployment;

        if ($employment === null) {
            return false;
        }

        if ($employment->termination_date !== null && ! $employment->termination_date->isFuture()) {
            return false;
        }

        if (! Company::query()->whereKey($terminal->company_id)->where('is_active', true)->exists()) {
            return false;
        }

        $employmentCompanyId = (int) ($employment->company_id ?? $employment->branch?->company_id);

        if (! $employee->hasPermission('view_all_companies') && $employmentCompanyId !== (int) $terminal->company_id) {
            return false;
        }

        if (
            ! $employee->hasPermission('view_all_branches')
            && ($employment->branch_id === null || (int) $employment->branch_id !== (int) $terminal->branch_id)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Operator masih berizin `pos.operate` dan masih punya akses ketat ke perusahaan + cabang terminal.
     */
    public static function userMayOperate(?User $user, PosTerminal $terminal): bool
    {
        return self::userHasTerminalPermission($user, $terminal, 'pos.operate');
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('sanctum')->user();

        // Akun portal eksternal (T5B-PR1, #1292) tidak pernah boleh memakai endpoint terminal POS.
        if ($user instanceof PortalAccount) {
            throw ApiErrorException::translated(403, 'pos.token_scope_restricted', 'pos.token_scope_restricted');
        }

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

        // Header perusahaan dari klien tidak boleh meng-override terminal, bahkan untuk user
        // `view_all_companies`: konteks POS hanya berasal dari record PosTerminal.
        $request->headers->remove(CompanyScopeResolver::HEADER);

        $request->query->replace(array_diff_key($request->query->all(), array_flip(self::LOCKED_KEYS)));

        // `Request::merge()` menulis ke query bag pada method aman (GET/HEAD). CompanyScopeResolver
        // menolak nilai non-string sebagai 0 (403), jadi method aman di-merge sebagai string.
        $request->merge($request->isMethodSafe()
            ? array_map(static fn (int $value): string => (string) $value, $context)
            : $context);

        $request->attributes->set(self::ATTRIBUTE, $terminal);
        $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, $context['company_id']);

        return $next($request);
    }
}
