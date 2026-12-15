<?php

namespace App\Http\Controllers\FieldSales;

use App\Actions\FieldSales\AttachFieldSalesVisitPhotoAction;
use App\Actions\FieldSales\CancelFieldSalesVisitAction;
use App\Actions\FieldSales\CheckInFieldSalesVisitAction;
use App\Actions\FieldSales\CheckOutFieldSalesVisitAction;
use App\Actions\FieldSales\UpdateFieldSalesVisitAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\FieldSales\AttachFieldSalesVisitPhotoRequest;
use App\Http\Requests\FieldSales\StoreFieldSalesVisitRequest;
use App\Http\Requests\FieldSales\UpdateFieldSalesVisitRequest;
use App\Http\Resources\FieldSales\FieldSalesVisitPhotoResource;
use App\Http\Resources\FieldSales\FieldSalesVisitResource;
use App\Models\Branch;
use App\Models\FieldSalesVisit;
use App\Models\User;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * API kunjungan Field Sales (T6C-FS-PR2, #1457).
 *
 * URL publik memakai ULID (`{visit}` -> route key `ulid`). Semua query dan record dibatasi
 * perusahaan aktif + cabang user; record cabang lain -> 404, perusahaan lain -> 403
 * (`company.scope_forbidden` dari middleware `ResolvesCompanyScope`).
 */
class FieldSalesVisitController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);
        $dateFrom = $this->dateFilter($request, ['date_from', 'start_date', 'from']);
        $dateTo = $this->dateFilter($request, ['date_to', 'end_date', 'to']);

        $visits = FieldSalesVisit::query()
            ->with(FieldSalesVisit::RESOURCE_RELATIONS)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when(is_numeric($request->input('sales_user_id')), fn ($query) => $query->where('sales_user_id', (int) $request->input('sales_user_id')))
            ->when(is_numeric($request->input('customer_id')), fn ($query) => $query->where('customer_id', (int) $request->input('customer_id')))
            ->when(
                is_string($request->input('status')) && $request->input('status') !== '',
                fn ($query) => $query->where('status', (string) $request->input('status')),
            )
            ->when($dateFrom !== null, fn ($query) => $query->whereDate('check_in_at', '>=', $dateFrom))
            ->when($dateTo !== null, fn ($query) => $query->whereDate('check_in_at', '<=', $dateTo))
            ->orderByDesc('check_in_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return FieldSalesVisitResource::collection($visits)->response();
    }

    public function show(FieldSalesVisit $visit): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($visit->branch_id, $this->resolveBranchScope(null));

        return $this->present($visit);
    }

    public function store(StoreFieldSalesVisitRequest $request, CheckInFieldSalesVisitAction $action): JsonResponse
    {
        $validated = $request->validated();
        $branchId = $this->resolveCheckInBranchId($request, $validated);

        $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));
        $this->abortUnlessBranchInActiveCompany($request, $branchId);

        $branch = Branch::query()->find($branchId);

        if ($branch === null) {
            throw ValidationException::withMessages(['branch_id' => __('field_sales.branch_required')]);
        }

        $visit = $action->execute($branch, $validated, $request->user());

        return $this->present($visit, 201);
    }

    public function update(
        UpdateFieldSalesVisitRequest $request,
        FieldSalesVisit $visit,
        CheckOutFieldSalesVisitAction $checkOutAction,
        CancelFieldSalesVisitAction $cancelAction,
        UpdateFieldSalesVisitAction $updateAction,
    ): JsonResponse {
        $validated = $request->validated();

        if ($request->wantsCheckOut()) {
            $visit = $checkOutAction->execute($visit, $validated, $request->user());
        } elseif ($request->wantsCancel()) {
            $visit = $cancelAction->execute($visit, $validated, $request->user());
        } else {
            $visit = $updateAction->execute($visit, $validated, $request->user());
        }

        return $this->present($visit);
    }

    public function attachPhoto(
        AttachFieldSalesVisitPhotoRequest $request,
        FieldSalesVisit $visit,
        AttachFieldSalesVisitPhotoAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        $photo = $action->execute($visit, (string) $validated['upload_id'], $validated, $request->user());

        return (new FieldSalesVisitPhotoResource($photo))->response()->setStatusCode(201);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveCheckInBranchId(Request $request, array $validated): int
    {
        if (isset($validated['branch_id'])) {
            return (int) $validated['branch_id'];
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            return $scopedBranchId;
        }

        $user = $request->user();
        $employmentBranchId = $user instanceof User
            ? $user->employee?->currentEmployment?->branch_id
            : null;

        if ($employmentBranchId !== null) {
            return (int) $employmentBranchId;
        }

        throw ValidationException::withMessages(['branch_id' => __('field_sales.branch_required')]);
    }

    /**
     * @param  list<string>  $keys
     */
    private function dateFilter(Request $request, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $request->input($key);

            if (is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1) {
                return $value;
            }
        }

        return null;
    }

    private function present(FieldSalesVisit $visit, int $status = 200): JsonResponse
    {
        $visit->load(FieldSalesVisit::RESOURCE_RELATIONS);

        return (new FieldSalesVisitResource($visit))->response()->setStatusCode($status);
    }
}
