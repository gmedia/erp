<?php

namespace App\Http\Controllers\Crm;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ValidatesCrmPayload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\SaveCrmActivityRequest;
use App\Http\Resources\Crm\CrmActivityResource;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Aktivitas CRM (T2C-PR2, #999). URL publik memakai `ulid` (Rule 10).
 *
 * Cabang aktivitas TIDAK diambil dari payload: diturunkan dari subjek (lead/peluang) yang
 * di-resolve, lalu subjek itu wajib berada di cabang yang diizinkan (404 seragam).
 */
class CrmActivityController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use ValidatesCrmPayload;

    /**
     * @var array<string, class-string<CrmLead|CrmOpportunity>>
     */
    private const SUBJECT_MODELS = [
        'lead' => CrmLead::class,
        'opportunity' => CrmOpportunity::class,
    ];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $companyId = $this->activeCompanyId($request);

        $activities = CrmActivity::query()
            ->with(CrmActivity::RESOURCE_RELATIONS)
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_numeric($request->input('assigned_to')), fn ($q) => $q->where('assigned_to', (int) $request->input('assigned_to')))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when(is_string($request->input('activity_type')) && $request->input('activity_type') !== '', fn ($q) => $q->where('activity_type', (string) $request->input('activity_type')))
            ->when(is_string($request->input('subject_type')) && isset(self::SUBJECT_MODELS[(string) $request->input('subject_type')]), fn ($q) => $q->where('subject_type', self::SUBJECT_MODELS[(string) $request->input('subject_type')]))
            ->when(is_numeric($request->input('subject_id')), fn ($q) => $q->where('subject_id', (int) $request->input('subject_id')))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', $term))
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return CrmActivityResource::collection($activities)->response();
    }

    public function show(CrmActivity $activity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($activity->branch_id, $this->resolveBranchScope(null));

        return $this->present($activity);
    }

    public function store(Request $request): JsonResponse
    {
        $subject = $this->resolveSubject($request);
        // Subjek milik perusahaan lain -> 404 seragam (#1181).
        // Parent legacy tanpa company_id = perusahaan default (selaras CompanyQueryScope).
        $subjectCompanyId = $subject->company_id !== null ? (int) $subject->company_id : $this->companyScopeResolver()->defaultCompanyId();

        if ($subjectCompanyId !== null && $subjectCompanyId !== $this->activeCompanyId($request)) {
            abort(404);
        }
        $this->ensureRecordInAllowedBranch($subject->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validateCrmPayload($request, SaveCrmActivityRequest::rulesFor(isCreate: true));

        $activity = CrmActivity::query()->create([
            ...$this->onlyEditable($validated),
            'branch_id' => $subject->branch_id,
            'company_id' => $subject->company_id,
            'subject_type' => $subject::class,
            'subject_id' => $subject->id,
            'status' => $validated['status'] ?? CrmActivity::STATUS_PLANNED,
            'created_by' => $request->user()?->id,
        ]);

        return $this->present($activity, 201);
    }

    public function update(Request $request, CrmActivity $activity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($activity->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validateCrmPayload($request, SaveCrmActivityRequest::rulesFor(isCreate: false));

        $activity->update($this->onlyEditable($validated));

        return $this->present($activity);
    }

    public function destroy(CrmActivity $activity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($activity->branch_id, $this->resolveBranchScope(null));

        return $this->destroyModel($activity);
    }

    /**
     * Tandai selesai. Cabang dicek sebelum mengubah apa pun.
     */
    public function complete(CrmActivity $activity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($activity->branch_id, $this->resolveBranchScope(null));

        // Aktivitas yang sudah selesai dikembalikan apa adanya (idempoten); yang dibatalkan ditolak.
        if ($activity->status === CrmActivity::STATUS_COMPLETED) {
            return $this->present($activity);
        }

        if ($activity->status === CrmActivity::STATUS_CANCELLED) {
            throw ApiErrorException::translated(422, 'crm.activity_cancelled', 'crm.activity_cancelled');
        }

        $activity->update([
            'status' => CrmActivity::STATUS_COMPLETED,
            'completed_at' => Carbon::now(),
        ]);

        return $this->present($activity);
    }

    /**
     * Resolve subjek (lead/peluang) dari `subject_type` + `subject_ulid` atau `subject_id`.
     * Subjek tidak ditemukan atau di luar cabang -> 404 seragam.
     */
    private function resolveSubject(Request $request): CrmLead|CrmOpportunity
    {
        $type = $request->input('subject_type');

        if (! is_string($type) || ! isset(self::SUBJECT_MODELS[$type])) {
            abort(404);
        }

        $ulid = $request->input('subject_ulid');
        $id = $request->input('subject_id');

        if (is_string($ulid) && $ulid !== '') {
            $query = self::SUBJECT_MODELS[$type]::query()->where('ulid', $ulid);
        } elseif (is_numeric($id)) {
            $query = self::SUBJECT_MODELS[$type]::query()->whereKey((int) $id);
        } else {
            abort(404);
        }

        /** @var CrmLead|CrmOpportunity|null $subject */
        $subject = $query->first();

        if ($subject === null) {
            abort(404);
        }

        return $subject;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function onlyEditable(array $validated): array
    {
        return collect($validated)
            ->only(['activity_type', 'title', 'description', 'scheduled_at', 'status', 'assigned_to'])
            ->all();
    }

    private function present(CrmActivity $activity, int $status = 200): JsonResponse
    {
        $activity->load(CrmActivity::RESOURCE_RELATIONS);

        return (new CrmActivityResource($activity))->response()->setStatusCode($status);
    }
}
