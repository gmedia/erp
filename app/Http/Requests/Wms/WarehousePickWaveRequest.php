<?php

namespace App\Http\Requests\Wms;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\DeliveryOrder;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi wave picking (T5C1-PR4, #1317).
 *
 * Otorisasi record route-bound dijalankan di `authorize()` SEBELUM aturan validasi,
 * sehingga ULID wave/tugas milik perusahaan atau cabang lain selalu 404 (anti-IDOR).
 * Payload FK yang lintas perusahaan/gudang menghasilkan 422.
 */
class WarehousePickWaveRequest extends AuthorizedFormRequest
{
    /**
     * @var list<string>
     */
    public const STATUSES = [
        WarehousePickWave::STATUS_DRAFT,
        WarehousePickWave::STATUS_RELEASED,
        WarehousePickWave::STATUS_IN_PROGRESS,
        WarehousePickWave::STATUS_COMPLETED,
        WarehousePickWave::STATUS_CANCELLED,
    ];

    public function authorize(): bool
    {
        $wave = $this->route('warehousePickWave');

        if ($wave instanceof WarehousePickWave) {
            $this->assertWaveVisible($wave);
            $this->assertTaskBelongsToWave($wave);
        }

        if (! $this->isMethodSafe()) {
            $this->assertPayloadScope();
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->routeIs('warehouse-pick-waves.eligible-delivery-orders')) {
            return [
                'warehouse_id' => ['required', 'integer', 'min:1'],
            ];
        }

        if ($this->isMethodSafe()) {
            return [
                'warehouse_id' => ['nullable', 'integer', 'min:1'],
                'status' => ['nullable', Rule::in(self::STATUSES)],
                'picking_mode' => ['nullable', Rule::in(WarehousePickWave::PICKING_MODES)],
                'search' => ['nullable', 'string', 'max:255'],
                'page' => ['nullable', 'integer', 'min:1'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ];
        }

        if ($this->isMethod('post') && $this->routeIs('warehouse-pick-waves.store')) {
            return [
                'warehouse_id' => ['required', 'integer', 'min:1'],
                'picking_mode' => ['sometimes', Rule::in(WarehousePickWave::PICKING_MODES)],
                'staging_bin_id' => ['nullable', 'integer', 'min:1'],
                'delivery_order_ids' => ['required', 'array', 'min:1', 'max:100'],
                'delivery_order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            ];
        }

        if ($this->routeIs('warehouse-pick-waves.confirm-pick')) {
            return [
                'picked_qty' => ['required', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
                'bin_code' => ['nullable', 'string', 'max:80'],
                'product_code' => ['nullable', 'string', 'max:80'],
                'lot_number' => ['nullable', 'string', 'max:80'],
            ];
        }

        if ($this->routeIs('warehouse-pick-waves.confirm-sortation')) {
            return [
                'allocations' => ['required', 'array', 'min:1', 'max:200'],
                'allocations.*.ulid' => ['required', 'string', 'size:26', 'distinct'],
                'allocations.*.sorted_qty' => ['nullable', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            ];
        }

        return [];
    }

    private function assertWaveVisible(WarehousePickWave $wave): void
    {
        if ((int) $wave->company_id !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()
            ->whereKey($wave->warehouse_id)
            ->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function assertTaskBelongsToWave(WarehousePickWave $wave): void
    {
        $task = $this->route('warehousePickTask');

        if ($task instanceof WarehousePickTask && (int) $task->warehouse_pick_wave_id !== (int) $wave->id) {
            throw new NotFoundHttpException;
        }
    }

    private function assertPayloadScope(): void
    {
        $warehouseId = $this->digitInteger($this->input('warehouse_id'));

        if ($warehouseId !== null) {
            $warehouse = Warehouse::query()
                ->whereKey($warehouseId)
                ->first(['id', 'branch_id', 'company_id']);

            // Gudang tidak ada dan gudang perusahaan lain -> 422 identik (anti existence-oracle).
            if ($warehouse === null) {
                throw $this->scopeMismatch('warehouse_id');
            }

            // Cek kepemilikan perusahaan SEBELUM cabang: gudang perusahaan lain harus menghasilkan 422
            // yang identik dengan gudang tidak ada, bukan 404 yang membocorkan keberadaan gudang.
            // Gudang legacy tanpa company_id: warisi cabang, lalu perusahaan default.
            $companyId = $warehouse->company_id !== null
                ? (int) $warehouse->company_id
                : ($this->companyIdFromBranch($warehouse->branch_id) ?? app(CompanyScopeResolver::class)->defaultCompanyId());

            if ($companyId !== null && $companyId !== $this->activeCompanyId()) {
                throw $this->scopeMismatch('warehouse_id');
            }

            $allowedBranchId = $this->allowedBranchId();

            if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }
        }

        $stagingBinId = $this->digitInteger($this->input('staging_bin_id'));

        if ($stagingBinId !== null && $warehouseId !== null) {
            $bin = WarehouseBin::query()->whereKey($stagingBinId)->first(['id', 'warehouse_id']);

            // Bin tidak ada dan bin gudang lain -> 422 identik (anti existence-oracle).
            if ($bin === null) {
                throw $this->scopeMismatch('staging_bin_id');
            }

            if ((int) $bin->warehouse_id !== $warehouseId) {
                throw $this->scopeMismatch('staging_bin_id');
            }
        }

        $orderIds = $this->input('delivery_order_ids');

        if (is_array($orderIds) && $warehouseId !== null) {
            $ids = [];

            foreach ($orderIds as $raw) {
                $id = $this->digitInteger($raw);

                // Bentuk ID tidak valid: `rules()` (`integer`) -> 422.
                if ($id === null) {
                    return;
                }

                $ids[] = $id;
            }

            $orders = DeliveryOrder::query()
                ->whereIn('id', $ids)
                ->get(['id', 'warehouse_id', 'company_id', 'branch_id']);

            // Ada ID yang tidak ada / lintas perusahaan -> 422 identik (anti existence-oracle).
            if ($orders->count() !== count(array_unique($ids))) {
                throw $this->scopeMismatch('delivery_order_ids');
            }

            foreach ($orders as $order) {
                // DO legacy tanpa company_id: warisi cabang, lalu perusahaan default.
                $orderCompanyId = $order->company_id !== null
                    ? (int) $order->company_id
                    : ($this->companyIdFromBranch($order->branch_id) ?? app(CompanyScopeResolver::class)->defaultCompanyId());

                if ((int) $order->warehouse_id !== $warehouseId
                    || ($orderCompanyId !== null && $orderCompanyId !== $this->activeCompanyId())) {
                    throw $this->scopeMismatch('delivery_order_ids');
                }
            }
        }
    }

    /**
     * Parse ID integer positif secara aman; null (bukan exception) bila bentuknya bukan digit,
     * agar `rules()` Laravel yang melaporkan 422 `integer`/`exists` alih-alih 404 dari authorize.
     */
    private function digitInteger(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }

    private function companyIdFromBranch(mixed $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $companyId = Branch::query()->whereKey((int) $branchId)->value('company_id');

        return $companyId === null ? null : (int) $companyId;
    }

    private function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    private function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId(),
        );
    }

    private function scopeMismatch(string $field): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'wms.pick_wave_scope_mismatch',
            'wms_api.pick_wave_scope_mismatch',
            ['field' => $field],
        );
    }
}
