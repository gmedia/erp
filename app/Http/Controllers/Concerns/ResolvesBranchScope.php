<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Resolves the branch_id that the current request is allowed to view.
 *
 * Policy:
 * - User with `view_all_branches` permission → honor requested branch_id (null = all).
 * - User with employee.branch_id set → forced to own branch (ignore request).
 * - User with employee.branch_id null (no branch assigned) → unscoped (legacy admin).
 *
 * Batas perusahaan (#1178): cabang hasil resolusi SELALU dibatasi ke perusahaan aktif request
 * (lihat {@see CompanyScopeResolver}); `view_all_branches` tanpa `view_all_companies` tidak pernah
 * melintasi perusahaan, dan `?branch_id=` milik perusahaan lain ditolak 403.
 */
trait ResolvesBranchScope
{
    /**
     * Parses the `branch_id` query param from a request and resolves it
     * through the branch-scope policy in a single call.
     *
     * Accepts both raw {@see Request} (query string parsing) and
     * {@see FormRequest} (validated input parsing).
     *
     * @return int|null null = unscoped; int = forced branch
     */
    protected function resolveBranchFromRequest(Request $request): ?int
    {
        if ($request instanceof FormRequest) {
            $requestedBranchId = $request->integer('branch_id') ?: null;
        } else {
            $branchIdRaw = $request->query('branch_id');
            $requestedBranchId = is_numeric($branchIdRaw) ? (int) $branchIdRaw : null;
        }

        return $this->resolveBranchScope($requestedBranchId);
    }

    /**
     * @param  int|null  $requestedBranchId  branch_id from request query
     * @return int|null null = unscoped; int = forced branch
     */
    protected function resolveBranchScope(?int $requestedBranchId): ?int
    {
        $user = Auth::user();

        return app(BranchScopeResolver::class)->resolve(
            $user,
            $requestedBranchId,
            companyId: $this->branchScopeCompanyId($user),
        );
    }

    /**
     * Perusahaan aktif untuk batas cabang. Tanpa user (job/console) tidak ada batas (perilaku lama).
     * User tanpa `view_all_companies` selalu terkunci pada perusahaannya sendiri (403 bila meminta lain).
     */
    protected function branchScopeCompanyId(?User $user): ?int
    {
        if ($user === null) {
            return null;
        }

        // FormRequest/Request yang memakai trait ini memakai dirinya sendiri; controller memakai request aktif.
        $request = $this instanceof Request ? $this : request();

        return app(CompanyScopeResolver::class)->resolve($request, $user);
    }

    /**
     * @return bool true when the caller is an "all-branches" admin.
     */
    protected function userCanViewAllBranches(?User $user): bool
    {
        return app(BranchScopeResolver::class)->userCanViewAllBranches($user);
    }

    protected function resolveUserBranchId(?User $user): ?int
    {
        return app(BranchScopeResolver::class)->resolveUserBranchId($user);
    }

    /**
     * Force the resolved branch scope into the request query bag, so every
     * downstream reader (`get`, `input`, `query`) sees the same branch.
     * `merge()` is not used: a `branch_id` already present in the query string
     * would win over the merged input value.
     */
    protected function applyBranchScopeToQuery(Request $request): void
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        if ($scopedBranchId === null) {
            $request->query->remove('branch_id');

            return;
        }

        $request->query->set('branch_id', (string) $scopedBranchId);
    }

    /**
     * Export counterpart of {@see applyBranchScopeToQuery()}: writes the resolved
     * scope into the validated filter array under the same `branch_id` key.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function scopeExportBranchFilter(array $validated): array
    {
        $validated['branch_id'] = $this->resolveBranchScope(
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        );

        return $validated;
    }

    /**
     * Store counterpart: forces branch_id into the validated payload so a
     * branch-scoped operator can only create records in their own branch.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function enforceBranchOnStore(array &$validated): void
    {
        $validated['branch_id'] = $this->resolveBranchScope(
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        );
    }

    /**
     * Update counterpart: drops branch_id from the validated payload when the
     * caller is branch-scoped, so an existing record cannot be moved elsewhere.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function stripBranchIfScoped(array &$validated): void
    {
        if ($this->resolveBranchScope(null) !== null) {
            unset($validated['branch_id']);
        }
    }

    /**
     * Abort with 404 when a record belongs to a branch outside the caller's scope.
     * 404 (not 403) is used so other branches' record IDs are not disclosed.
     */
    protected function abortUnlessBranchInScope(?int $recordBranchId): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null && $recordBranchId !== $scopedBranchId) {
            abort(404);
        }

        // Defense-in-depth: cabang record harus milik perusahaan aktif (view_all_branches tanpa
        // view_all_companies tidak melintasi perusahaan). Cabang legacy tanpa company_id = perusahaan default.
        $user = Auth::user();
        $companyId = $user !== null ? $this->branchScopeCompanyId($user) : null;

        if ($companyId !== null && $recordBranchId !== null) {
            $branch = Branch::query()->whereKey($recordBranchId)->first(['id', 'company_id']);

            // Cabang legacy tanpa company_id = perusahaan default (konsisten dengan CompanyQueryScope).
            if ($branch !== null) {
                $branchCompanyId = $branch->company_id ?? app(CompanyScopeResolver::class)->defaultCompanyId();

                if ($branchCompanyId !== null && (int) $branchCompanyId !== $companyId) {
                    abort(404);
                }
            }
        }
    }

    /**
     * Apply branch scope to a query, accounting for models where the
     * branch_id column has been moved to a related table (e.g. Employee).
     *
     * @param  Builder  $query  The Eloquent query to scope.
     * @param  int|null  $branchId  The resolved branch ID; null = unscoped.
     * @param  string  $modelClass  The fully-qualified model class name.
     */
    protected function scoped(Builder $query, ?int $branchId, string $modelClass): Builder
    {
        return app(BranchScopeResolver::class)->applyScope($query, $branchId, $modelClass);
    }
}
