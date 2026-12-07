<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Write-hook `company_id` untuk tabel inti legacy (T4D-PR2, #1077).
 *
 * Saat `creating`, `company_id` yang sudah terisi dipertahankan. Bila kosong: dari `branch_id`,
 * lalu gudang (`warehouse_id` / `from_warehouse_id`, termasuk cabang gudang), lalu perusahaan
 * default. Tanpa cache statis agar aman untuk Octane.
 *
 * @mixin Model
 */
trait AssignsCompanyId
{
    public static function bootAssignsCompanyId(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', static::resolveCompanyIdFor($model));
            }
        });
    }

    public static function resolveCompanyIdFor(Model $model): ?int
    {
        $branchId = $model->getAttribute('branch_id');
        if ($branchId !== null) {
            $companyId = Branch::query()->whereKey($branchId)->value('company_id');
            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        foreach (['warehouse_id', 'from_warehouse_id'] as $column) {
            $warehouseId = $model->getAttribute($column);
            if ($warehouseId !== null) {
                $companyId = self::companyIdFromWarehouse($warehouseId);
                if ($companyId !== null) {
                    return $companyId;
                }
            }
        }

        return self::defaultCompanyId();
    }

    public static function companyIdFromWarehouse(int|string $warehouseId): ?int
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id', 'company_id']);
        if ($warehouse === null) {
            return null;
        }

        if ($warehouse->company_id !== null) {
            return (int) $warehouse->company_id;
        }

        if ($warehouse->branch_id !== null) {
            $companyId = Branch::query()->whereKey($warehouse->branch_id)->value('company_id');

            return $companyId !== null ? (int) $companyId : null;
        }

        return null;
    }

    public static function defaultCompanyId(): ?int
    {
        $id = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function initializeAssignsCompanyId(): void
    {
        $this->mergeFillable(['company_id']);
        $this->mergeCasts(['company_id' => 'integer']);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
