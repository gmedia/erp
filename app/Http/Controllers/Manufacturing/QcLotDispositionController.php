<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\QuarantineProductLotAction;
use App\Actions\Manufacturing\RejectProductLotAction;
use App\Actions\Manufacturing\ReleaseProductLotAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\QcLotDispositionRequest;
use App\Http\Resources\Manufacturing\QcLotDispositionResource;
use App\Http\Resources\Wms\ProductLotResource;
use App\Models\ProductLot;
use App\Models\QcLotDisposition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Disposisi status lot karena inspeksi mutu (T6B-PR4, #1335).
 *
 * Endpoint karantina/rilis/tolak memakai permission `qc_lot_disposition` dan scope
 * perusahaan + cabang yang sama dengan modul WMS. Lot lintas perusahaan/cabang -> 404
 * (anti-IDOR); transisi tidak sah -> 422 `qc.invalid_lot_transition`.
 */
class QcLotDispositionController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function quarantine(QcLotDispositionRequest $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureAccessible($request, $productLot);

        $lot = app(QuarantineProductLotAction::class)->execute(
            $productLot,
            null,
            (string) $request->validated()['reason'],
            Auth::id(),
        );

        return $this->present($lot);
    }

    public function release(QcLotDispositionRequest $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureAccessible($request, $productLot);

        $lot = app(ReleaseProductLotAction::class)->execute(
            $productLot,
            null,
            (string) $request->validated()['reason'],
            Auth::id(),
        );

        return $this->present($lot);
    }

    public function reject(QcLotDispositionRequest $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureAccessible($request, $productLot);

        $lot = app(RejectProductLotAction::class)->execute(
            $productLot,
            null,
            (string) $request->validated()['reason'],
            Auth::id(),
        );

        return $this->present($lot);
    }

    public function dispositions(QcLotDispositionRequest $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureAccessible($request, $productLot);

        $perPage = (int) ($request->validated()['per_page'] ?? 50);

        $rows = QcLotDisposition::query()
            ->where('product_lot_id', $productLot->id)
            ->with(['productLot', 'inspection', 'disposedBy'])
            ->orderByDesc('disposed_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return QcLotDispositionResource::collection($rows)->response();
    }

    /**
     * Lot lintas perusahaan/cabang -> 404 (anti-IDOR). Data legacy tanpa `company_id`
     * dianggap milik perusahaan default (selaras CompanyQueryScope).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureAccessible(Request $request, ProductLot $lot): void
    {
        $companyId = $this->activeCompanyId($request);
        $recordCompanyId = $lot->company_id !== null
            ? (int) $lot->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($recordCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->resolveBranchScope(null);
        $branchId = $lot->getAttribute('branch_id');

        if ($allowedBranchId !== null && $branchId !== null && (int) $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function present(ProductLot $lot): JsonResponse
    {
        $lot->load(['branch', 'product', 'warehouse']);

        return (new ProductLotResource($lot))->response();
    }
}
