<?php

namespace App\Http\Controllers\Wms;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\ProductLot;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\Wms\WmsZplLabelGenerator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint cetak label ZPL II bin & lot produk (T7C-PR3, #1583).
 *
 * Akses memakai permission WMS/inventori yang sudah ada; record lintas perusahaan/cabang
 * dijawab 404 seragam (anti-IDOR). Label dihasilkan oleh {@see WmsZplLabelGenerator}.
 */
class WmsLabelController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(private readonly WmsZplLabelGenerator $labels) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'type' => ['required', 'string', Rule::in(['bin', 'lot'])],
            'ulid' => ['required', 'string', 'size:26'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();
        $ulid = (string) $validated['ulid'];

        if ($validated['type'] === 'bin') {
            return $this->binLabel($request, $this->resolveBin($request, $ulid));
        }

        return $this->lotLabel($request, $this->resolveLot($request, $ulid));
    }

    public function binLabel(Request $request, WarehouseBin $warehouseBin): JsonResponse
    {
        $this->ensureBinAccessible($request, $warehouseBin);
        $format = $this->resolveFormat($request, WmsZplLabelGenerator::FORMAT_4X2);
        $zpl = $this->labels->generateBinLabel($warehouseBin, $format);

        return $this->labelResponse('bin', $format, $warehouseBin->ulid, $warehouseBin->code, $zpl);
    }

    public function lotLabel(Request $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureLotAccessible($request, $productLot);
        $format = $this->resolveFormat($request, WmsZplLabelGenerator::FORMAT_4X6);
        $zpl = $this->labels->generateLotLabel($productLot, $format);

        return $this->labelResponse('lot', $format, $productLot->ulid, $productLot->lot_number, $zpl);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function resolveFormat(Request $request, string $default): string
    {
        $raw = $request->query('format', $request->query('size', $default));
        $format = is_string($raw) ? rtrim(strtolower(trim($raw)), '"') : $default;

        $validator = Validator::make(['format' => $format], [
            'format' => ['required', 'string', Rule::in([WmsZplLabelGenerator::FORMAT_4X2, WmsZplLabelGenerator::FORMAT_4X6])],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $format;
    }

    private function labelResponse(string $type, string $format, string $ulid, string $code, string $zpl): JsonResponse
    {
        return response()->json(['data' => [
            'type' => $type,
            'format' => $format,
            'ulid' => $ulid,
            'code' => $code,
            'zpl' => $zpl,
        ]]);
    }

    private function resolveBin(Request $request, string $ulid): WarehouseBin
    {
        $bin = WarehouseBin::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->where('ulid', $ulid)
            ->first();

        if ($bin === null) {
            throw new NotFoundHttpException;
        }

        return $bin;
    }

    private function resolveLot(Request $request, string $ulid): ProductLot
    {
        $lot = ProductLot::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->where('ulid', $ulid)
            ->first();

        if ($lot === null) {
            throw new NotFoundHttpException;
        }

        return $lot;
    }

    private function ensureBinAccessible(Request $request, WarehouseBin $bin): void
    {
        $companyId = $this->activeCompanyId($request);

        if ((int) $bin->company_id !== $companyId) {
            throw new NotFoundHttpException;
        }

        $warehouse = $this->warehouseFor($bin->warehouse_id, $companyId);
        $this->ensureRecordInAllowedBranch(
            $warehouse->branch_id === null ? null : (int) $warehouse->branch_id,
            $this->resolveBranchScope(null),
        );
    }

    private function ensureLotAccessible(Request $request, ProductLot $lot): void
    {
        $companyId = $this->activeCompanyId($request);

        if ($lot->company_id !== null && (int) $lot->company_id !== $companyId) {
            throw new NotFoundHttpException;
        }

        $warehouse = $this->warehouseFor($lot->warehouse_id, $companyId);
        $allowedBranchId = $this->resolveBranchScope(null);

        $this->ensureRecordInAllowedBranch((int) $lot->branch_id, $allowedBranchId);
        $this->ensureRecordInAllowedBranch(
            $warehouse->branch_id === null ? null : (int) $warehouse->branch_id,
            $allowedBranchId,
        );
    }

    private function warehouseFor(int $warehouseId, int $companyId): Warehouse
    {
        $warehouse = Warehouse::query()
            ->whereKey($warehouseId)
            ->first(['id', 'company_id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        if ($warehouse->company_id !== null && (int) $warehouse->company_id !== $companyId) {
            throw new NotFoundHttpException;
        }

        return $warehouse;
    }
}
