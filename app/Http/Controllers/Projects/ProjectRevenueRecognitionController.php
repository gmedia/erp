<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\RecognizeProjectRevenueAction;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\RecognizeProjectRevenueRequest;
use App\Http\Resources\Projects\ProjectRevenueRecognitionResource;
use App\Models\Project;
use App\Models\ProjectRevenueRecognition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengakuan pendapatan proyek PSAK 72 (T4C-PR3b, #1113). Cakupan cabang di perusahaan aktif diperiksa
 * SEBELUM validasi body dan seragam 404 (tanpa oracle lintas perusahaan). Pengakuan bersifat final (diposting); tidak ada update/hapus. Rute memakai ULID.
 */
class ProjectRevenueRecognitionController extends Controller
{
    use ScopesProjectChildren;

    public function __construct(private readonly RecognizeProjectRevenueAction $recognize) {}

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        $recognitions = ProjectRevenueRecognition::query()
            ->with('journalEntry:id,entry_number')
            ->where('project_id', $project->id)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->paginate($this->perPage($request));

        return ProjectRevenueRecognitionResource::collection($recognitions)->response();
    }

    public function show(Request $request, Project $project, ProjectRevenueRecognition $recognition): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);
        $this->ensureChildBelongsToProject($project, $recognition);

        return (new ProjectRevenueRecognitionResource($recognition->load(['project', 'journalEntry:id,entry_number'])))->response();
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        $validated = $request->validate(RecognizeProjectRevenueRequest::rulesFor());

        $recognition = $this->recognize->execute(
            $project,
            (string) $validated['recognition_date'],
            isset($validated['estimated_total_cost']) ? (string) $validated['estimated_total_cost'] : null,
            $validated['notes'] ?? null,
            $request->user()?->id,
        );

        return (new ProjectRevenueRecognitionResource($recognition))->response()->setStatusCode(201);
    }
}
