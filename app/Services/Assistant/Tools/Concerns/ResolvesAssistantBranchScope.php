<?php

namespace App\Services\Assistant\Tools\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilderContract;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilderContract;
use Illuminate\Http\Request;

/**
 * Helper bersama tool asisten: menentukan cabang efektif secara strict dan
 * tidak pernah membaca Auth::user() maupun helper global `request()` (Octane-safe, #1178).
 * User selalu diteruskan eksplisit; perusahaan diturunkan dari user, bukan dari request aktif.
 *
 * Batas perusahaan: user tanpa `view_all_companies` (termasuk yang punya `view_all_branches`) selalu
 * terkunci pada perusahaannya sendiri; `branch_id` milik perusahaan lain ditolak 403.
 */
trait ResolvesAssistantBranchScope
{
    /**
     * @return int|null null = semua cabang di perusahaan user (hanya untuk view_all_branches); int = cabang yang diizinkan
     *
     * @throws ApiErrorException 403 bila cabang tidak diizinkan atau milik perusahaan lain
     */
    protected function resolveStrictBranch(User $user, ?int $requestedBranchId): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            $user,
            $requestedBranchId,
            strict: true,
            companyId: $this->assistantCompanyId($user),
        );
    }

    /**
     * Perusahaan user (employment aktif, selain itu perusahaan default). Memakai Request kosong milik
     * pemanggilan ini sehingga tidak pernah mewarisi konteks perusahaan request/job lain (anti singleton
     * poisoning). Null hanya bila tabel `companies` kosong (tidak ada tenant yang bisa bocor).
     */
    protected function assistantCompanyId(User $user): ?int
    {
        return app(CompanyScopeResolver::class)->resolve(Request::create('/internal/assistant'), $user, includeQuery: false);
    }

    /**
     * Cabang yang boleh diakses user di perusahaannya (kosong = tidak ada akses); null bila tidak ada
     * perusahaan sama sekali. Dipakai untuk tabel tanpa kolom `company_id`.
     *
     * @return list<int>|null
     */
    protected function assistantBranchIds(User $user): ?array
    {
        $companyId = $this->assistantCompanyId($user);

        return $companyId === null ? null : app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId);
    }

    /**
     * Batasi query (Eloquent/Query Builder) ke perusahaan user pada kolom berkualifikasi tabel
     * (mis. `sales_orders.company_id`). Baris legacy tanpa company_id ikut hanya untuk perusahaan default.
     */
    protected function scopeToUserCompany(EloquentBuilderContract|QueryBuilderContract $query, User $user, string $column): void
    {
        CompanyQueryScope::applyColumn($query, $column, $this->assistantCompanyId($user));
    }
}
