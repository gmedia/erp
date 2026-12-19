<?php

namespace App\Http\Controllers\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\BomVersion;
use App\Models\BomVersionOutput;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderOutput;
use App\Services\Manufacturing\JointCostAllocationService;
use App\Support\Accounting\BcMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Output process manufacturing (T9B-PR3, #1683): daftar/sinkron output standar per versi BOM dan
 * output aktual per perintah produksi, serta pratinjau alokasi biaya bersama (co-product/by-product).
 *
 * Rute memakai ULID (`BomVersion`, `ProductionOrder`). Seluruh data dibatasi perusahaan aktif lewat
 * {@see ResolvesCompanyScope}; record perusahaan lain ditolak 403 `company.scope_forbidden`.
 */
class ManufacturingOutputController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    public function showBomOutputs(Request $request, BomVersion $bomVersion): JsonResponse
    {
        $this->assertBomVersionInCompanyScope($request, $bomVersion);

        $outputs = BomVersionOutput::query()
            ->where('bom_version_id', $bomVersion->id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $outputs->map(fn (BomVersionOutput $output): array => $this->bomOutputPayload($output))->values()->all(),
        ]);
    }

    public function syncBomOutputs(Request $request, BomVersion $bomVersion): JsonResponse
    {
        $this->assertBomVersionInCompanyScope($request, $bomVersion);
        $companyId = $this->activeCompanyId($request);

        $validated = $request->validate([
            'outputs' => ['bail', 'required', 'array', 'max:200'],
            'outputs.*' => ['bail', 'required', 'array'],
            'outputs.*.product_id' => ['bail', 'required', 'integer', 'distinct', 'exists:products,id'],
            'outputs.*.output_role' => ['bail', 'required', 'string', 'in:primary,co_product,by_product'],
            'outputs.*.yield_quantity' => ['bail', 'required', 'numeric', 'gt:0'],
            'outputs.*.allocation_method' => ['bail', 'sometimes', 'string', 'in:nrv,weight,fixed_percent,by_product_credit'],
            'outputs.*.allocation_percent' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0', 'lte:100'],
            'outputs.*.estimated_selling_price' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.separable_further_cost' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.physical_weight_factor' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
        ]);

        $this->assertOutputProductsInCompany($validated['outputs'], $companyId);

        $created = DB::transaction(function () use ($bomVersion, $validated, $companyId): array {
            /** @var BomVersion $locked */
            $locked = BomVersion::query()->lockForUpdate()->findOrFail($bomVersion->id);

            if ($locked->status === BomVersion::STATUS_ARCHIVED) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_version_locked', 'manufacturing.bom_version_locked');
            }

            BomVersionOutput::query()->where('bom_version_id', $locked->id)->delete();

            $rows = [];

            foreach ($validated['outputs'] as $row) {
                $rows[] = BomVersionOutput::query()->create([
                    'company_id' => $companyId,
                    'bom_version_id' => $locked->id,
                    'product_id' => (int) $row['product_id'],
                    'output_role' => (string) $row['output_role'],
                    'yield_quantity' => $this->decimal($row['yield_quantity'], 4),
                    'allocation_method' => (string) ($row['allocation_method'] ?? 'nrv'),
                    'allocation_percent' => isset($row['allocation_percent'])
                        ? $this->decimal($row['allocation_percent'], 4)
                        : null,
                    'estimated_selling_price' => $this->decimal($row['estimated_selling_price'] ?? '0', 4),
                    'separable_further_cost' => $this->decimal($row['separable_further_cost'] ?? '0', 4),
                    'physical_weight_factor' => $this->decimal($row['physical_weight_factor'] ?? '1', 4),
                ]);
            }

            return $rows;
        });

        return response()->json([
            'data' => array_map(fn (BomVersionOutput $output): array => $this->bomOutputPayload($output), $created),
        ]);
    }

    public function showOrderOutputs(Request $request, ProductionOrder $productionOrder): JsonResponse
    {
        $this->assertOrderInCompanyScope($request, $productionOrder);

        $outputs = ProductionOrderOutput::query()
            ->where('production_order_id', $productionOrder->id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $outputs->map(fn (ProductionOrderOutput $output): array => $this->orderOutputPayload($output))->values()->all(),
        ]);
    }

    public function syncOrderOutputs(Request $request, ProductionOrder $productionOrder): JsonResponse
    {
        $this->assertOrderInCompanyScope($request, $productionOrder);

        $companyId = $productionOrder->company_id !== null
            ? (int) $productionOrder->company_id
            : $this->activeCompanyId($request);

        $validated = $request->validate([
            'outputs' => ['bail', 'required', 'array', 'max:200'],
            'outputs.*' => ['bail', 'required', 'array'],
            'outputs.*.product_id' => ['bail', 'required', 'integer', 'distinct', 'exists:products,id'],
            'outputs.*.output_role' => ['bail', 'required', 'string', 'in:primary,co_product,by_product'],
            'outputs.*.allocation_method' => ['bail', 'sometimes', 'string', 'in:nrv,weight,fixed_percent,by_product_credit'],
            'outputs.*.allocation_percent' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0', 'lte:100'],
            'outputs.*.planned_qty' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.actual_good_qty' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.scrap_qty' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.estimated_selling_price' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.separable_further_cost' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.physical_weight_factor' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.lot_code' => ['bail', 'sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $this->assertOutputProductsInCompany($validated['outputs'], $companyId);

        $created = DB::transaction(function () use ($productionOrder, $validated, $companyId): array {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($productionOrder->id);

            if (in_array($locked->status, [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CANCELLED], true)) {
                throw ApiErrorException::translated(422, 'manufacturing.production_order_submitted_locked', 'manufacturing.production_order_submitted_locked');
            }

            ProductionOrderOutput::query()->where('production_order_id', $locked->id)->delete();

            $rows = [];

            foreach ($validated['outputs'] as $row) {
                $rows[] = ProductionOrderOutput::query()->create([
                    'company_id' => $companyId,
                    'production_order_id' => $locked->id,
                    'product_id' => (int) $row['product_id'],
                    'output_role' => (string) $row['output_role'],
                    'allocation_method' => (string) ($row['allocation_method'] ?? 'nrv'),
                    'allocation_percent' => isset($row['allocation_percent'])
                        ? $this->decimal($row['allocation_percent'], 4)
                        : null,
                    'planned_qty' => $this->decimal($row['planned_qty'] ?? '0', 4),
                    'actual_good_qty' => $this->decimal($row['actual_good_qty'] ?? '0', 4),
                    'scrap_qty' => $this->decimal($row['scrap_qty'] ?? '0', 4),
                    'estimated_selling_price' => $this->decimal($row['estimated_selling_price'] ?? '0', 4),
                    'separable_further_cost' => $this->decimal($row['separable_further_cost'] ?? '0', 4),
                    'physical_weight_factor' => $this->decimal($row['physical_weight_factor'] ?? '1', 4),
                    'lot_code' => isset($row['lot_code']) && $row['lot_code'] !== '' ? (string) $row['lot_code'] : null,
                ]);
            }

            return $rows;
        });

        return response()->json([
            'data' => array_map(fn (ProductionOrderOutput $output): array => $this->orderOutputPayload($output), $created),
        ]);
    }

    public function previewAllocation(
        Request $request,
        ProductionOrder $productionOrder,
        JointCostAllocationService $allocator,
    ): JsonResponse {
        $this->assertOrderInCompanyScope($request, $productionOrder);

        $validated = $request->validate([
            'overhead_cost' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs' => ['bail', 'sometimes', 'array', 'max:200'],
            'outputs.*' => ['bail', 'required', 'array'],
            'outputs.*.output_role' => ['bail', 'sometimes', 'string', 'in:primary,co_product,by_product'],
            'outputs.*.actual_good_qty' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.allocation_method' => ['bail', 'sometimes', 'string', 'in:nrv,weight,fixed_percent,by_product_credit'],
            'outputs.*.allocation_percent' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0', 'lte:100'],
            'outputs.*.estimated_selling_price' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.separable_further_cost' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
            'outputs.*.physical_weight_factor' => ['bail', 'sometimes', 'nullable', 'numeric', 'gte:0'],
        ]);

        $overhead = isset($validated['overhead_cost'])
            ? $this->decimal($validated['overhead_cost'], 2)
            : $this->previewOverhead($productionOrder);

        $totalJointPool = bcadd(bcadd((string) $productionOrder->material_cost, '0', 2), $overhead, 2);

        $rows = [];

        if (isset($validated['outputs'])) {
            foreach ($validated['outputs'] as $index => $row) {
                $rows[] = [
                    'key' => $index,
                    'output_role' => (string) ($row['output_role'] ?? 'primary'),
                    'actual_good_qty' => $this->decimal($row['actual_good_qty'] ?? '0', 4),
                    'allocation_method' => (string) ($row['allocation_method'] ?? 'nrv'),
                    'allocation_percent' => isset($row['allocation_percent'])
                        ? $this->decimal($row['allocation_percent'], 4)
                        : null,
                    'estimated_selling_price' => $this->decimal($row['estimated_selling_price'] ?? '0', 4),
                    'separable_further_cost' => $this->decimal($row['separable_further_cost'] ?? '0', 4),
                    'physical_weight_factor' => $this->decimal($row['physical_weight_factor'] ?? '1', 4),
                ];
            }
        } else {
            $outputs = ProductionOrderOutput::query()
                ->where('production_order_id', $productionOrder->id)
                ->orderBy('id')
                ->get();

            foreach ($outputs as $output) {
                $rows[] = [
                    'key' => $output->id,
                    'output_role' => (string) $output->output_role,
                    'actual_good_qty' => (string) $output->actual_good_qty,
                    'allocation_method' => (string) $output->allocation_method,
                    'allocation_percent' => $output->allocation_percent !== null ? (string) $output->allocation_percent : null,
                    'estimated_selling_price' => (string) $output->estimated_selling_price,
                    'separable_further_cost' => (string) $output->separable_further_cost,
                    'physical_weight_factor' => (string) $output->physical_weight_factor,
                ];
            }
        }

        return response()->json([
            'data' => $allocator->allocate($totalJointPool, $rows),
            'total_joint_pool' => $totalJointPool,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bomOutputPayload(BomVersionOutput $output): array
    {
        return [
            'id' => $output->id,
            'ulid' => $output->ulid,
            'company_id' => $output->company_id,
            'bom_version_id' => $output->bom_version_id,
            'product_id' => $output->product_id,
            'output_role' => $output->output_role,
            'yield_quantity' => (string) $output->yield_quantity,
            'allocation_method' => $output->allocation_method,
            'allocation_percent' => $output->allocation_percent !== null ? (string) $output->allocation_percent : null,
            'estimated_selling_price' => (string) $output->estimated_selling_price,
            'separable_further_cost' => (string) $output->separable_further_cost,
            'physical_weight_factor' => (string) $output->physical_weight_factor,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderOutputPayload(ProductionOrderOutput $output): array
    {
        return [
            'id' => $output->id,
            'ulid' => $output->ulid,
            'company_id' => $output->company_id,
            'production_order_id' => $output->production_order_id,
            'product_id' => $output->product_id,
            'output_role' => $output->output_role,
            'allocation_method' => $output->allocation_method,
            'allocation_percent' => $output->allocation_percent !== null ? (string) $output->allocation_percent : null,
            'planned_qty' => (string) $output->planned_qty,
            'actual_good_qty' => (string) $output->actual_good_qty,
            'scrap_qty' => (string) $output->scrap_qty,
            'estimated_selling_price' => (string) $output->estimated_selling_price,
            'separable_further_cost' => (string) $output->separable_further_cost,
            'physical_weight_factor' => (string) $output->physical_weight_factor,
            'allocated_total_cost' => (string) $output->allocated_total_cost,
            'allocated_unit_cost' => (string) $output->allocated_unit_cost,
            'lot_code' => $output->lot_code,
        ];
    }

    private function assertBomVersionInCompanyScope(Request $request, BomVersion $bomVersion): void
    {
        $bomVersion->loadMissing('header');
        $header = $bomVersion->header;
        $companyId = $header->company_id;

        $this->abortUnlessCompanyInScope($request, $companyId !== null ? (int) $companyId : null);

        $branchId = $header->branch_id;

        if ($branchId === null) {
            $branchId = Product::query()->whereKey($header->finished_product_id)->value('branch_id');
        }

        $this->abortUnlessBranchInScope($branchId !== null ? (int) $branchId : null);
    }

    private function assertOrderInCompanyScope(Request $request, ProductionOrder $productionOrder): void
    {
        $companyId = $productionOrder->company_id;

        $this->abortUnlessCompanyInScope($request, $companyId !== null ? (int) $companyId : null);
        $this->abortUnlessBranchInScope($productionOrder->branch_id !== null ? (int) $productionOrder->branch_id : null);
    }

    /**
     * @param  list<array<string, mixed>>  $outputs
     */
    private function assertOutputProductsInCompany(array $outputs, int $companyId): void
    {
        $productIds = array_map(static fn (array $row): int => (int) $row['product_id'], $outputs);
        $visibleIds = Product::query()
            ->visibleToCompany($companyId)
            ->whereIn('id', $productIds)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        foreach ($outputs as $index => $row) {
            if (! in_array((int) $row['product_id'], $visibleIds, true)) {
                throw ValidationException::withMessages([
                    "outputs.{$index}.product_id" => __('manufacturing_outputs.invalid_product'),
                ]);
            }
        }
    }

    private function previewOverhead(ProductionOrder $productionOrder): string
    {
        $orderOverhead = bcadd((string) $productionOrder->overhead_cost, '0', 2);

        if (bccomp($orderOverhead, '0', 2) > 0) {
            return $orderOverhead;
        }

        $version = $productionOrder->bomVersion;

        if ($version === null || bccomp((string) $version->standard_batch_size, '0', 4) <= 0) {
            return '0.00';
        }

        $scaled = bcmul((string) $version->standard_overhead_cost, (string) $productionOrder->quantity, 6);

        return BcMath::round(bcdiv($scaled, (string) $version->standard_batch_size, 6), 2);
    }

    private function decimal(mixed $value, int $scale): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        if ($text === '' || ! is_numeric($text)) {
            return bcadd('0', '0', $scale);
        }

        if (preg_match('/^[+-]?\d+(?:\.\d+)?$/', $text) !== 1) {
            $text = sprintf('%.8F', (float) $text);
        }

        return BcMath::round($text, $scale);
    }
}
