<?php

namespace App\Http\Controllers\Recruitment;

use App\Actions\Recruitment\ConvertApplicantToEmployeeAction;
use App\Actions\Recruitment\TransitionJobApplicantStageAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recruitment\SaveJobApplicantRequest;
use App\Http\Requests\Recruitment\TransitionJobApplicantRequest;
use App\Http\Resources\Recruitment\JobApplicantResource;
use App\Models\JobApplicant;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pelamar recruitment (T6D-PR1, #1391). Tahap diubah hanya lewat transisi; konversi menjadi karyawan
 * lewat aksi konversi. Pelamar yang sudah punya penawaran atau karyawan tidak dapat dihapus (422).
 */
class JobApplicantController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId($request);

        $applicants = JobApplicant::query()
            ->where('company_id', $companyId)
            ->when($allowedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $allowedBranchId))
            ->when($request->query('stage'), fn (Builder $query, mixed $stage) => $query->where('stage', (string) $stage))
            ->when($request->query('job_vacancy_id'), fn (Builder $query, mixed $id) => $query->where('job_vacancy_id', (int) $id))
            ->orderBy('applied_at')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return JobApplicantResource::collection($applicants)->response();
    }

    public function store(SaveJobApplicantRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $validated['applied_at'] ??= now();

        $applicant = DB::transaction(function () use ($validated): JobApplicant {
            $uploadId = $validated['resume_upload_id'] ?? null;

            $applicant = JobApplicant::query()->create($validated);

            if ($uploadId !== null) {
                $path = app(PromoteChunkedUploadAction::class)->execute((string) $uploadId, SaveJobApplicantRequest::RESUME_PURPOSE);
                $applicant->forceFill(['resume_path' => $path])->save();
            }

            return $applicant;
        });

        return (new JobApplicantResource($applicant->refresh()))->response()->setStatusCode(201);
    }

    public function show(Request $request, JobApplicant $jobApplicant): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobApplicant);

        return (new JobApplicantResource($jobApplicant))->response();
    }

    public function update(SaveJobApplicantRequest $request, JobApplicant $jobApplicant): JsonResponse
    {
        $validated = $request->validated();

        if ($jobApplicant->isTerminal() && $validated !== []) {
            throw ApiErrorException::translated(
                422,
                'recruitment.applicant_stage_terminal',
                'recruitment.applicant_stage_terminal',
            );
        }

        $jobApplicant->update($validated);

        return (new JobApplicantResource($jobApplicant->refresh()))->response();
    }

    public function destroy(Request $request, JobApplicant $jobApplicant): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobApplicant);

        if ($jobApplicant->offers()->exists() || $jobApplicant->converted_employee_id !== null) {
            throw ApiErrorException::translated(422, 'recruitment.applicant_in_use', 'recruitment.applicant_in_use');
        }

        $jobApplicant->delete();

        return response()->json(null, 204);
    }

    public function transition(TransitionJobApplicantRequest $request, JobApplicant $jobApplicant): JsonResponse
    {
        $applicant = app(TransitionJobApplicantStageAction::class)->execute($jobApplicant, (string) $request->validated('stage'));

        return (new JobApplicantResource($applicant))->response();
    }

    public function convert(Request $request, JobApplicant $jobApplicant): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobApplicant);

        $employee = app(ConvertApplicantToEmployeeAction::class)->execute($jobApplicant);

        return (new JobApplicantResource($jobApplicant->refresh()))
            ->additional(['employee' => ['id' => $employee->id, 'ulid' => $employee->ulid]])
            ->response();
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRecordAccessible(Request $request, JobApplicant $applicant): void
    {
        if ((int) $applicant->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }

        $allowedBranchId = $this->allowedBranchId($request);

        if ($allowedBranchId !== null && $applicant->branch_id !== null && (int) $applicant->branch_id !== $allowedBranchId) {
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
