<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Kontrabon\AcknowledgeKontrabonRequest;
use App\Http\Requests\Kontrabon\SaveKontrabonRequest;
use App\Http\Resources\Finance\KontrabonResource;
use App\Models\Kontrabon;
use App\Models\User;
use App\Services\Finance\Kontrabon\KontrabonService;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API Kontrabon / Tukar Faktur (T7B1-PR3, #1582).
 *
 * URL publik memakai ULID (`{kontrabon}`). Semua query dan aksi dibatasi perusahaan
 * aktif (`ResolvesCompanyScope`) dan cabang user (`ResolvesBranchScope`); record
 * perusahaan lain -> 403 `company.scope_forbidden`, cabang lain -> 404.
 */
class KontrabonController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $query = Kontrabon::query()
            ->with(Kontrabon::RESOURCE_RELATIONS)
            ->withCount('items')
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId));

        if ($scopedBranchId !== null) {
            $query->where('branch_id', $scopedBranchId);
        }

        if (is_string($request->input('type')) && $request->input('type') !== '') {
            $query->where('type', $request->input('type'));
        }

        if (is_string($request->input('status')) && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $operator) {
            $value = $request->input($param);

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $date = trim($value);
            $query->where(function (Builder $inner) use ($date, $operator): void {
                $inner->whereDate('receipt_date', $operator, $date)
                    ->orWhere(function (Builder $fallback) use ($date, $operator): void {
                        $fallback->whereNull('receipt_date')
                            ->whereDate('created_at', $operator, $date);
                    });
            });
        }

        if (is_numeric($request->input('customer_id'))) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }

        if (is_numeric($request->input('supplier_id'))) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        $search = $request->input('search') ?? $request->input('q');

        if (is_string($search) && trim($search) !== '') {
            $term = '%' . addcslashes(trim($search), '%_\\') . '%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('kontrabon_number', 'like', $term)
                    ->orWhere('reference_number', 'like', $term)
                    ->orWhere('recipient_name', 'like', $term);
            });
        }

        $kontrabons = $query->orderByDesc('id')->paginate($perPage);

        return KontrabonResource::collection($kontrabons)->response();
    }

    public function store(SaveKontrabonRequest $request, KontrabonService $service): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveStoreBranchId($request, $validated);

        $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));
        $this->abortUnlessBranchInActiveCompany($request, $branchId);

        $kontrabon = $service->create($validated, $companyId, $branchId, $request->user()?->id);

        return (new KontrabonResource($kontrabon))->response()->setStatusCode(201);
    }

    public function show(Kontrabon $kontrabon): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        return (new KontrabonResource(
            $kontrabon->loadCount('items')->load(Kontrabon::RESOURCE_RELATIONS),
        ))->response();
    }

    public function update(SaveKontrabonRequest $request, Kontrabon $kontrabon, KontrabonService $service): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validated();

        if (array_key_exists('branch_id', $validated)) {
            if ($this->resolveBranchScope(null) !== null) {
                unset($validated['branch_id']);
            } elseif ($validated['branch_id'] !== null) {
                $branchId = StrictPositiveInt::coerce($validated['branch_id']);
                $this->abortUnlessBranchInActiveCompany($request, $branchId);
                $validated['branch_id'] = $branchId;
            }
        }

        $kontrabon = $service->update($kontrabon, $validated);

        return (new KontrabonResource($kontrabon))->response();
    }

    public function destroy(Kontrabon $kontrabon, KontrabonService $service): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        $service->delete($kontrabon);

        return response()->json(null, 204);
    }

    public function acknowledge(
        AcknowledgeKontrabonRequest $request,
        Kontrabon $kontrabon,
        KontrabonService $service,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        $kontrabon = $service->acknowledge($kontrabon, $request->validated(), $request->user()?->id);

        return (new KontrabonResource($kontrabon))->response();
    }

    public function complete(Kontrabon $kontrabon, KontrabonService $service): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        $kontrabon = $service->complete($kontrabon);

        return (new KontrabonResource($kontrabon))->response();
    }

    public function cancel(Kontrabon $kontrabon, KontrabonService $service): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($kontrabon->branch_id, $this->resolveBranchScope(null));

        $kontrabon = $service->cancel($kontrabon, request()->user()?->id);

        return (new KontrabonResource($kontrabon))->response();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveStoreBranchId(Request $request, array $validated): int
    {
        $requestedBranchId = StrictPositiveInt::coerce($validated['branch_id'] ?? null);
        $branchId = $this->resolveBranchScope($requestedBranchId);

        if ($branchId === null) {
            $branchId = $requestedBranchId;
        }

        if ($branchId === null) {
            $user = $request->user();
            $employmentBranchId = $user instanceof User
                ? $user->employee?->currentEmployment?->branch_id
                : null;
            $branchId = $employmentBranchId !== null ? (int) $employmentBranchId : null;
        }

        if ($branchId === null) {
            throw ApiErrorException::translated(422, 'kontrabon.branch_required', 'kontrabon.branch_required');
        }

        return $branchId;
    }
}
