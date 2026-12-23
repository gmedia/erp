<?php

namespace App\Http\Controllers;

use App\Actions\Wms\CancelLandedCostAction;
use App\Actions\Wms\CreateLandedCostAction;
use App\Actions\Wms\PostLandedCostAction;
use App\Actions\Wms\UpdateLandedCostAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Wms\StoreLandedCostRequest;
use App\Http\Requests\Wms\UpdateLandedCostRequest;
use App\Http\Resources\Wms\LandedCostResource;
use App\Models\LandedCost;
use App\Models\Supplier;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Landed cost (T2B-PR7, #1015). Isolasi cabang: record di luar cabang user -> 404 SEBELUM validasi.
 *
 * Route key ULID (Core Rule 10). Query param diperiksa `is_string` agar `?search[]=x` tidak 500.
 */
class LandedCostController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope($this->intQuery($request, 'branch_id'));
        $search = $this->stringQuery($request, 'search');
        $status = $this->stringQuery($request, 'status');
        $allocationMethod = $this->stringQuery($request, 'allocation_method');
        $goodsReceiptId = $this->intQuery($request, 'goods_receipt_id');
        $dateFrom = $this->dateQuery($request, 'start_date');
        $dateTo = $this->dateQuery($request, 'end_date');

        $companyId = $this->activeCompanyId($request);

        $query = LandedCost::query()
            ->with(['branch', 'goodsReceipt'])
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->when($allowedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $allowedBranchId))
            ->when($status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when($allocationMethod !== '', fn (Builder $q) => $q->where('allocation_method', $allocationMethod))
            ->when($goodsReceiptId !== null, fn (Builder $q) => $q->where('goods_receipt_id', $goodsReceiptId))
            ->when($dateFrom !== '', fn (Builder $q) => $q->whereDate('cost_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn (Builder $q) => $q->whereDate('cost_date', '<=', $dateTo))
            ->when($search !== '', fn (Builder $q) => $q->where('landed_cost_number', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderByDesc('cost_date')
            ->orderByDesc('id');

        return LandedCostResource::collection($query->paginate(min(max($this->intQuery($request, 'per_page') ?? 15, 1), 100)))->response();
    }

    public function store(StoreLandedCostRequest $request, CreateLandedCostAction $action): JsonResponse
    {
        $landedCost = $action->execute($request->validated());

        return (new LandedCostResource($landedCost))->response()->setStatusCode(201);
    }

    public function show(LandedCost $landedCost): JsonResponse
    {
        $this->ensureInAllowedBranch($landedCost);

        return (new LandedCostResource($landedCost->load(LandedCost::RESOURCE_RELATIONS)))->response();
    }

    public function update(UpdateLandedCostRequest $request, LandedCost $landedCost, UpdateLandedCostAction $action): JsonResponse
    {
        $this->ensureInAllowedBranch($landedCost);

        $updated = $action->execute($landedCost, $request->validated());

        return (new LandedCostResource($updated))->response();
    }

    public function destroy(LandedCost $landedCost): JsonResponse
    {
        $this->ensureInAllowedBranch($landedCost);

        // Status dicek ulang di bawah kunci baris agar tidak ada TOCTOU dengan post/cancel paralel.
        TransactionRetrier::run(function () use ($landedCost): void {
            /** @var LandedCost $locked */
            $locked = LandedCost::query()->whereKey($landedCost->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== LandedCost::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_not_draft', 'wms.landed_cost_not_draft');
            }

            $locked->delete();
        }, 'concurrency.conflict');

        return response()->json(null, 204);
    }

    public function post(LandedCost $landedCost, PostLandedCostAction $action): JsonResponse
    {
        $this->ensureInAllowedBranch($landedCost);

        $posted = $action->execute($landedCost, Auth::id());

        return (new LandedCostResource($posted->load(LandedCost::RESOURCE_RELATIONS)))->response();
    }

    public function cancel(LandedCost $landedCost, CancelLandedCostAction $action): JsonResponse
    {
        $this->ensureInAllowedBranch($landedCost);

        $cancelled = $action->execute($landedCost, Auth::id());

        return (new LandedCostResource($cancelled->load(LandedCost::RESOURCE_RELATIONS)))->response();
    }

    protected function payloadReferences(): array
    {
        return [
            'lines.*.supplier_id' => Supplier::class,
        ];
    }

    /**
     * 404 seragam untuk record di luar cabang user (tidak membocorkan eksistensi).
     */
    private function ensureInAllowedBranch(LandedCost $landedCost): void
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && (int) $landedCost->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Parameter query integer; array/teks dibuang (tidak 500).
     */
    private function intQuery(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function stringQuery(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Tanggal `Y-m-d` yang valid; selain itu dibuang agar tidak menyebabkan error SQL.
     */
    private function dateQuery(Request $request, string $key): string
    {
        $value = $this->stringQuery($request, $key);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : '';
    }
}
