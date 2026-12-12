<?php

namespace App\Http\Controllers\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\Manufacturing\SubcontractComponentIssueResource;
use App\Models\SubcontractComponentIssue;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Daftar & detail pengeluaran komponen subkontrak (T6B-PR5, #1343), hanya baca.
 *
 * Dibaca jika izin `subcontract_component_issue` dimiliki. Cakupan perusahaan + cabang (lewat gudang)
 * diperiksa sebelum detail ditampilkan; record di luar cakupan selalu 404.
 */
class SubcontractComponentIssueController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'subcontract_order_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'product_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'warehouse_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $activeCompanyId = $this->activeCompanyId($request);

        $query = SubcontractComponentIssue::query()
            ->tap(fn ($builder) => CompanyQueryScope::apply($builder, $activeCompanyId))
            ->with(SubcontractComponentIssueResource::RELATIONS)
            ->when($scopedBranchId !== null, fn ($builder) => $builder->whereHas(
                'warehouse',
                fn ($warehouse) => $warehouse->where('branch_id', $scopedBranchId),
            ));

        foreach (['subcontract_order_id', 'product_id', 'warehouse_id'] as $filter) {
            $query->when($request->filled($filter), fn ($builder) => $builder->where($filter, $request->input($filter)));
        }

        $issues = $query->orderByDesc('id')->paginate($perPage);

        return SubcontractComponentIssueResource::collection($issues)->response();
    }

    public function show(Request $request, SubcontractComponentIssue $subcontractComponentIssue): JsonResponse
    {
        $this->ensureInScope($request, $subcontractComponentIssue);

        $subcontractComponentIssue->load(SubcontractComponentIssueResource::RELATIONS);

        return (new SubcontractComponentIssueResource($subcontractComponentIssue))->response();
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureInScope(Request $request, SubcontractComponentIssue $issue): void
    {
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);
        $issueCompanyId = $issue->company_id;

        if ($activeCompanyId !== null && (int) $issueCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            $warehouseBranchId = (int) ($issue->warehouse->branch_id ?? 0);

            if ($warehouseBranchId !== $scopedBranchId) {
                throw new NotFoundHttpException;
            }
        }

        // Defense-in-depth: cabang gudang harus milik perusahaan aktif (view_all_branches tidak melintasi).
        $warehouseCompanyId = $issue->warehouse->company_id;

        if ($activeCompanyId !== null && $warehouseCompanyId !== null && (int) $warehouseCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }
    }
}
