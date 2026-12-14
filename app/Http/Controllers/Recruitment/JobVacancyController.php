<?php

namespace App\Http\Controllers\Recruitment;

use App\Actions\Recruitment\TransitionJobVacancyStatusAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recruitment\SaveJobVacancyRequest;
use App\Http\Requests\Recruitment\TransitionJobVacancyRequest;
use App\Http\Resources\Recruitment\JobVacancyResource;
use App\Models\JobVacancy;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lowongan kerja recruitment (T6D-PR1, #1391). Semua record dikunci ke perusahaan aktif (404 bila
 * milik perusahaan lain) dan cabang pengguna. Lowongan yang masih punya pelamar tidak dapat dihapus (422).
 */
class JobVacancyController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId($request);

        $vacancies = JobVacancy::query()
            ->where('company_id', $companyId)
            ->when($allowedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $allowedBranchId))
            ->when($request->query('status'), fn (Builder $query, mixed $status) => $query->where('status', (string) $status))
            ->withCount('applicants as applicants_count')
            ->orderBy('code')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return JobVacancyResource::collection($vacancies)->response();
    }

    public function store(SaveJobVacancyRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);

        $vacancy = JobVacancy::query()->create($validated);

        return (new JobVacancyResource($vacancy->refresh()))->response()->setStatusCode(201);
    }

    public function show(Request $request, JobVacancy $jobVacancy): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobVacancy);

        return (new JobVacancyResource($jobVacancy->loadCount('applicants as applicants_count')))->response();
    }

    public function update(SaveJobVacancyRequest $request, JobVacancy $jobVacancy): JsonResponse
    {
        $jobVacancy->update($request->validated());

        return (new JobVacancyResource($jobVacancy->refresh()))->response();
    }

    public function transition(TransitionJobVacancyRequest $request, JobVacancy $jobVacancy): JsonResponse
    {
        $vacancy = app(TransitionJobVacancyStatusAction::class)->execute($jobVacancy, (string) $request->validated('status'));

        return (new JobVacancyResource($vacancy->loadCount('applicants as applicants_count')))->response();
    }

    public function destroy(Request $request, JobVacancy $jobVacancy): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobVacancy);

        if ($jobVacancy->applicants()->exists()) {
            throw ApiErrorException::translated(422, 'recruitment.vacancy_in_use', 'recruitment.vacancy_in_use');
        }

        $jobVacancy->delete();

        return response()->json(null, 204);
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 seragam, cabang di luar scope pengguna -> 404.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRecordAccessible(Request $request, JobVacancy $vacancy): void
    {
        if ((int) $vacancy->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }

        $allowedBranchId = $this->allowedBranchId($request);

        if ($allowedBranchId !== null && $vacancy->branch_id !== null && (int) $vacancy->branch_id !== $allowedBranchId) {
            abort(404);
        }
    }

    private function allowedBranchId(Request $request): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId($request),
        );
    }
}
