<?php

namespace App\Http\Controllers\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\SaveWorkCenterRequest;
use App\Http\Resources\Manufacturing\WorkCenterResource;
use App\Models\BomRoutingOperation;
use App\Models\WorkCenter;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Master Work Center (Track 6B, T6B-PR1, #1332). Rute memakai ULID; data dibatasi perusahaan + cabang.
 *
 * Cakupan perusahaan/cabang diperiksa SEBELUM validasi payload (anti-oracle). Work center tanpa
 * `branch_id` adalah data bersama yang terbaca semua cabang; mengubahnya hanya oleh pengguna tanpa
 * batasan cabang.
 */
class WorkCenterController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'is_active' => ['bail', 'nullable', 'in:0,1,true,false'],
            'per_page' => ['bail', 'nullable', 'integer'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $activeCompanyId = $this->activeCompanyId($request);
        $companyBranchIds = app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $activeCompanyId);
        $search = $request->input('search');

        $centers = WorkCenter::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $activeCompanyId))
            ->with(WorkCenter::RESOURCE_RELATIONS)
            ->where(fn ($query) => $query->whereIn('branch_id', $companyBranchIds)->orWhereNull('branch_id'))
            ->when($scopedBranchId !== null, fn ($query) => $query->where(fn ($inner) => $inner->where('branch_id', $scopedBranchId)->orWhereNull('branch_id')))
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';

                $query->where(fn ($inner) => $inner->where('code', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return WorkCenterResource::collection($centers)->response();
    }

    public function show(Request $request, WorkCenter $workCenter): JsonResponse
    {
        $this->ensureInScope($request, $workCenter);

        return $this->present($workCenter);
    }

    public function store(Request $request): JsonResponse
    {
        $activeCompanyId = $this->activeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = $this->intOrNull($request->input('branch_id'));
        $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);

        $branchId = app(BranchScopeResolver::class)->constrainToCompany(
            $scopedBranchId ?? $requestedBranchId,
            $activeCompanyId,
        );

        $data = SaveWorkCenterRequest::validate($request, null, $activeCompanyId);
        $data['company_id'] = $activeCompanyId;
        $data['branch_id'] = $branchId;

        $workCenter = WorkCenter::query()->create($data);

        return $this->present($workCenter, 201);
    }

    public function update(Request $request, WorkCenter $workCenter): JsonResponse
    {
        $this->ensureInScope($request, $workCenter, writable: true);

        $companyId = (int) $workCenter->company_id;
        $data = SaveWorkCenterRequest::validate($request, $workCenter, $companyId);
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            if (array_key_exists('branch_id', $data) && $this->intOrNull($data['branch_id']) !== $scopedBranchId) {
                throw new AuthorizationException;
            }

            unset($data['branch_id']);
        } elseif (array_key_exists('branch_id', $data)) {
            $this->ensureTargetBranchAllowed($this->intOrNull($data['branch_id']), $scopedBranchId);
            $data['branch_id'] = app(BranchScopeResolver::class)->constrainToCompany(
                $this->intOrNull($data['branch_id']),
                $companyId,
            );
        }

        $workCenter->update($data);

        return $this->present($workCenter);
    }

    public function destroy(Request $request, WorkCenter $workCenter): JsonResponse
    {
        $this->ensureInScope($request, $workCenter, writable: true);

        // FK bom_routing_operations.work_center_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (BomRoutingOperation::query()->where('work_center_id', $workCenter->id)->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.work_center_in_use', 'manufacturing.work_center_in_use');
        }

        return $this->destroyModel($workCenter);
    }

    /**
     * Sembunyikan keberadaan record perusahaan lain (404) alih-alih 403 (anti-oracle lintas perusahaan).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Perusahaan aktif + cabang yang diizinkan. Setiap ketidakcocokan menjadi 404 seragam (anti-oracle)
     * dan diperiksa SEBELUM validasi payload.
     */
    private function ensureInScope(Request $request, WorkCenter $workCenter, bool $writable = false): void
    {
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);
        $recordCompanyId = (int) $workCenter->company_id;

        if ($activeCompanyId !== null && $recordCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($writable) {
            // Work center bersama (`branch_id` null) hanya boleh diubah/dihapus pengguna tanpa batasan cabang.
            // Samakan dengan precedent {@see BillOfMaterialController::ensureWritable()}.
            if ($scopedBranchId !== null && (int) $workCenter->branch_id !== $scopedBranchId) {
                throw new NotFoundHttpException;
            }

            return;
        }

        // Baca `show()`: `branch_id` null = work center bersama; hanya record milik cabang lain yang ditolak.
        if ($workCenter->branch_id !== null && $scopedBranchId !== null && (int) $workCenter->branch_id !== $scopedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }

    private function present(WorkCenter $workCenter, int $status = 200): JsonResponse
    {
        $workCenter->refresh()->load(WorkCenter::RESOURCE_RELATIONS);

        return (new WorkCenterResource($workCenter))->response()->setStatusCode($status);
    }
}
