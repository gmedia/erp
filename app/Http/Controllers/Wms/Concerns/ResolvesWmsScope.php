<?php

namespace App\Http\Controllers\Wms\Concerns;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Models\Branch;
use App\Models\Warehouse;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Helper bersama controller WMS lot/serial/barcode (T2B-PR3, #1014).
 *
 * - `parsePositiveId()` menolak bool, float, array, nol, negatif, dan string selain digit murni
 *   (anti-bypass: `true`, `"+2"`, `2.0` tidak pernah lolos sebagai ID).
 * - `positiveIntRule()` memasang guard yang sama ke validasi `exists:` (`bail`).
 * - `stringParam()` menjaga query string agar `?search[]=x` tidak memicu HTTP 500.
 * - `companyIdForBranch()` menurunkan `company_id` dari cabang, bukan dari default DB.
 */
trait ResolvesWmsScope
{
    use ResolvesBranchScope;

    protected function parsePositiveId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Rule `bail` yang memvalidasi bentuk ID positif sebelum `exists:`.
     */
    protected function positiveIntRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if ($this->isPositiveIdentifier($value)) {
                    return;
                }

                $fail('validation.integer');
            }

            private function isPositiveIdentifier(mixed $value): bool
            {
                return (is_int($value) && $value > 0)
                    || (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1);
            }
        };
    }

    /**
     * Integer >= 0 (string digit murni atau int). Nilai lain (bool, array, teks, desimal) -> null.
     */
    protected function parseNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^(0|[1-9]\d*)\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    protected function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Pengecekan cabang gudang sebelum validasi. Hanya ID positif yang diperiksa;
     * nilai lain dibiarkan jatuh ke validasi (422).
     */
    protected function ensureWarehouseIdInScope(mixed $warehouseId): void
    {
        $id = $this->parsePositiveId($warehouseId);

        if ($id === null) {
            return;
        }

        $warehouseBranchId = Warehouse::query()->whereKey($id)->value('branch_id');
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && $warehouseBranchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * FK-safe: `company_id` diambil dari cabang; tidak bergantung pada `companies.id = 1`.
     */
    protected function companyIdForBranch(int $branchId): ?int
    {
        return Branch::query()->whereKey($branchId)->value('company_id');
    }
}
