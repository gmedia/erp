<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Project;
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
        $this->ensureRecordInAllowedBranch($project->branch_id, $this->resolveBranchScope(null));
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
