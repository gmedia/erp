<?php

namespace App\Services\CustomFields;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Asset;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Penentu record route-bound untuk nilai field kustom (T6A-PR3, #1415).
 *
 * Whitelist entity tertutup: string dari URL hanya dipetakan ke model di sini, tidak pernah dipakai
 * sebagai nama tabel/kelas. Record hanya ditemukan bila berada dalam perusahaan aktif DAN cabang yang
 * boleh diakses user. Kegagalan (tidak ada / perusahaan lain / cabang tidak diizinkan) selalu `null`,
 * sehingga pemanggil menjawab 404 yang sama (anti-oracle keberadaan).
 *
 * Kolom `company_id` / `branch_id` dideteksi dari skema tabel, bukan ditebak per entity.
 */
final class CustomFieldEntityLocator
{
    /**
     * @var array<string, class-string<Model>>
     */
    private const MODELS = [
        'customers' => Customer::class,
        'suppliers' => Supplier::class,
        'products' => Product::class,
        'employees' => Employee::class,
        'assets' => Asset::class,
        'goods_receipts' => GoodsReceipt::class,
        'delivery_orders' => DeliveryOrder::class,
        'purchase_orders' => PurchaseOrder::class,
        'sales_orders' => SalesOrder::class,
    ];

    public function __construct(
        private readonly BranchScopeResolver $branches,
        private readonly CompanyScopeResolver $companies,
    ) {}

    /**
     * Apakah entity termasuk whitelist (kunci sama dengan `CustomFieldDefinition::ENTITIES`).
     */
    public function isSupported(string $entity): bool
    {
        return isset(self::MODELS[$entity]) && in_array($entity, CustomFieldDefinition::ENTITIES, true);
    }

    /**
     * Temukan record dalam perusahaan + cabang yang boleh diakses. `null` = tidak terlihat (404 seragam).
     */
    public function find(string $entity, int $entityId, int $companyId, ?User $user): ?Model
    {
        if (! $this->isSupported($entity) || $entityId < 1) {
            return null;
        }

        $modelClass = self::MODELS[$entity];
        /** @var Builder<Model> $query */
        $query = $modelClass::query()->whereKey($entityId);

        $this->applyCompany($query, $companyId);
        $this->applyBranch($query, $companyId, $user);

        $record = $query->first();

        return $record instanceof Model ? $record : null;
    }

    /**
     * Daftar record yang terlihat user (perusahaan + cabang), dibatasi `$limit`. Dipakai ekspor nilai agar
     * cakupan sama persis dengan `find()` (satu definisi scope).
     *
     * @return list<Model>
     */
    public function visibleRecords(string $entity, int $companyId, ?User $user, ?int $onlyId, int $limit): array
    {
        if (! $this->isSupported($entity)) {
            return [];
        }

        $modelClass = self::MODELS[$entity];
        /** @var Builder<Model> $query */
        $query = $modelClass::query();

        $this->applyCompany($query, $companyId);
        $this->applyBranch($query, $companyId, $user);

        if ($onlyId !== null) {
            $query->whereKey($onlyId);
        }

        return $query->orderBy($query->getModel()->getQualifiedKeyName())->limit($limit)->get()->all();
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyCompany(Builder $query, int $companyId): void
    {
        $model = $query->getModel();

        if (Schema::hasColumn($model->getTable(), 'company_id')) {
            CompanyQueryScope::apply($query, $companyId);

            return;
        }

        if ($model instanceof Employee) {
            // Karyawan tanpa kolom company: perusahaan ditentukan oleh penempatan aktif.
            $query->whereHas('currentEmployment', fn (Builder $q) => $q->where('company_id', $companyId));

            return;
        }

        // Entity berbasis cabang saja: cabang harus milik perusahaan aktif (legacy tanpa company = default).
        $query->whereHas('branch', fn (Builder $branch) => $branch->where(fn (Builder $inner) => $inner
            ->where('company_id', $companyId)
            ->when(
                $companyId === $this->companies->defaultCompanyId(),
                fn (Builder $legacy) => $legacy->orWhereNull('company_id'),
            )));
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyBranch(Builder $query, int $companyId, ?User $user): void
    {
        $model = $query->getModel();

        // Tanpa cabang yang diizinkan, hasil harus kosong (fail-closed), bukan tanpa filter.
        $allowed = $this->branches->allowedBranchIds($user, $companyId);
        $branchIds = $allowed === [] ? [0] : $allowed;

        if ($model instanceof Employee) {
            $query->whereHas('currentEmployment', fn (Builder $q) => $q->whereIn('branch_id', $branchIds));

            return;
        }

        if (Schema::hasColumn($model->getTable(), 'branch_id')) {
            $query->whereIn($model->qualifyColumn('branch_id'), $branchIds);
        }
    }
}
