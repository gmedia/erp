<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\RecognizeProjectRevenueAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\RecognizeProjectRevenueRequest;
use App\Http\Resources\Projects\ProjectRevenueRecognitionResource;
use App\Models\Project;
use App\Models\ProjectRevenueRecognition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengakuan pendapatan proyek PSAK 72 (T4C-PR3b, #1113). Cakupan cabang (404) dan perusahaan (403) diperiksa
 * SEBELUM validasi body. Pengakuan bersifat final (diposting); tidak ada update/hapus. Rute memakai ULID.
 */
class ProjectRevenueRecognitionController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    public function __construct(private readonly RecognizeProjectRevenueAction $recognize) {}

    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectScope($request, $project);

        $recognitions = ProjectRevenueRecognition::query()
            ->where('project_id', $project->id)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->paginate($this->perPage($request));

        return ProjectRevenueRecognitionResource::collection($recognitions)->response();
    }

    public function show(Request $request, Project $project, ProjectRevenueRecognition $recognition): JsonResponse
    {
        $this->authorizeProjectScope($request, $project);
        $this->ensureChildBelongsToProject($project, $recognition);

        return (new ProjectRevenueRecognitionResource($recognition->load(['project', 'journalEntry'])))->response();
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectScope($request, $project);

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

    /**
     * Cabang (404) lalu perusahaan (403), keduanya sebelum validasi.
     */
    private function authorizeProjectScope(Request $request, Project $project): void
    {
        $this->authorizeProject($project);
        $this->abortUnlessCompanyInScope($request, $project->company_id !== null ? (int) $project->company_id : null);
    }
}
