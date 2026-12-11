<?php

namespace App\Http\Requests\Wms;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Models\WarehousePutawayRule;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi CRUD aturan directed putaway (T5C1-PR2, #1310).
 *
 * Cakupan perusahaan/cabang dan konsistensi gudang-zona-kategori ditegakkan controller
 * (404 anti-IDOR untuk record lintas perusahaan, 422 untuk FK payload lintas gudang).
 * Record route-bound (rule/warehouse) milik perusahaan atau cabang lain ditolak 404 di
 * authorize() SEBELUM validasi, sehingga payload tidak valid pun tidak membocorkan keberadaan.
 */
class WarehousePutawayRuleRequest extends AuthorizedFormRequest
{
    /**
     * Record route-bound milik perusahaan lain atau cabang lain -> 404 SEBELUM validasi (anti-IDOR).
     */
    public function authorize(): bool
    {
        $rule = $this->route('warehousePutawayRule');

        if ($rule instanceof WarehousePutawayRule) {
            $this->assertRuleAccessible($rule);
        }

        $warehouse = $this->route('warehouse');

        if ($warehouse instanceof Warehouse) {
            $this->assertWarehouseAccessible($warehouse);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return $this->indexRules();
        }

        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');
        $required = $isUpdate ? 'sometimes' : 'required';

        return [
            // Tanpa `exists:` lintas tenant: keberadaan/scope FK ditegakkan controller dengan 404/422
            // seragam, sehingga id perusahaan lain tidak menjadi oracle keberadaan data.
            'warehouse_id' => [$required, 'integer', 'min:1'],
            'name' => [$required, 'string', 'max:120'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:999999'],
            'product_category_id' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'required_temperature_class' => ['nullable', Rule::in(WarehouseLocationRequest::TEMPERATURE_CLASSES)],
            'target_zone_id' => ['nullable', 'integer', 'min:1'],
            'target_bin_type' => ['sometimes', Rule::in(WarehouseLocationRequest::BIN_TYPES)],
            'prefer_same_product_bin' => ['sometimes', 'boolean'],
            'prefer_same_lot_bin' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function indexRules(): array
    {
        // Filter GET tidak memakai `exists:` lintas tenant: query sudah di-scope `company_id`,
        // sehingga id milik perusahaan lain tidak boleh menjadi oracle keberadaan data.
        return [
            'warehouse_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'product_category_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    private function assertRuleAccessible(WarehousePutawayRule $rule): void
    {
        if ((int) $rule->company_id !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()->whereKey($rule->warehouse_id)->first(['id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function assertWarehouseAccessible(Warehouse $warehouse): void
    {
        if ($this->warehouseCompanyId($warehouse) !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function warehouseCompanyId(Warehouse $warehouse): ?int
    {
        if ($warehouse->company_id !== null) {
            return (int) $warehouse->company_id;
        }

        if ($warehouse->branch_id !== null) {
            $companyId = Branch::query()->whereKey($warehouse->branch_id)->value('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        // Gudang legacy tanpa company_id/cabang dianggap milik perusahaan default.
        return app(CompanyScopeResolver::class)->defaultCompanyId();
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
}
