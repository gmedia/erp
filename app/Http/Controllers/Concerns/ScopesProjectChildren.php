<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Project;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan cabang untuk sub-resource proyek (T4C-PR1, #1073). Dipakai controller tugas/anggota/milestone.
 *
 * Proyek di luar cabang user -> 404. Anak yang bukan milik proyek pada URL -> 404.
 * Pemeriksaan dilakukan SEBELUM validasi body agar keberadaan data cabang lain tidak bocor lewat 422.
 */
trait ScopesProjectChildren
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    protected function authorizeProject(Project $project): void
    {
        // Perusahaan proyek wajib perusahaan aktif request; selain itu 404 (anti-oracle lintas perusahaan).
        // Proyek legacy tanpa company_id dianggap milik perusahaan default.
        $resolver = app(CompanyScopeResolver::class);
        $request = request();
        $activeCompanyId = $this->resolveActiveCompanyId($request);
        $projectCompanyId = $project->company_id !== null ? (int) $project->company_id : $resolver->defaultCompanyId();

        if ($projectCompanyId !== null && $projectCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $this->ensureRecordInAllowedBranch($project->branch_id, $this->resolveBranchScope(null));
    }

    /**
     * Perusahaan aktif request (fail-closed 403 bila tidak dapat ditentukan).
     */
    protected function resolveActiveCompanyId(Request $request): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($request, $request->user());

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    /**
     * Cakupan cabang + perusahaan untuk record bercabang (profitabilitas, serapan tenaga kerja).
     * Cabang record wajib termasuk cabang yang diizinkan user DI PERUSAHAAN AKTIF; selain itu 404
     * (tanpa oracle keberadaan lintas perusahaan/cabang). Dipanggil SEBELUM validasi query/body.
     */
    protected function ensureBranchInCompanyScope(Request $request, ?int $recordBranchId): int
    {
        $companyId = $this->resolveActiveCompanyId($request);
        $allowed = app(BranchScopeResolver::class)->allowedBranchIds($request->user(), $companyId);

        if ($recordBranchId === null || ! in_array($recordBranchId, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $companyId;
    }

    protected function ensureChildBelongsToProject(Project $project, Model $child): void
    {
        if ((int) $child->getAttribute('project_id') !== (int) $project->id) {
            throw new NotFoundHttpException;
        }
    }

    protected function perPage(Request $request): int
    {
        return min(max((int) $request->integer('per_page', 15), 1), 100);
    }
}
