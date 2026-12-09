<?php

namespace App\Http\Controllers\Wms\Concerns;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Models\Branch;
use App\Models\Product;
use App\Models\StockMovementLot;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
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
    use ResolvesCompanyScope;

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

                $fail('validation.integer')->translate();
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
     * Parameter daftar bersama (search, sort, direction, per_page, status). Nilai di luar whitelist
     * jatuh ke default; array query tidak pernah memicu 500.
     *
     * @param  list<string>  $sortable
     * @param  list<string>  $statuses
     * @return array{search: string, term: string, sort: string, direction: string, per_page: int, status: ?string}
     */
    protected function parseListFilters(Request $request, array $sortable, array $statuses): array
    {
        $search = $this->stringParam($request, 'search');
        $sort = $request->input('sort');
        $status = $request->input('status');

        return [
            'search' => $search,
            'term' => '%' . addcslashes($search, '%_\\') . '%',
            'sort' => is_string($sort) && in_array($sort, $sortable, true) ? $sort : 'created_at',
            'direction' => $request->input('direction') === 'asc' ? 'asc' : 'desc',
            'per_page' => min(max($this->parseNonNegativeInt($request->input('per_page')) ?? 15, 1), 100),
            'status' => is_string($status) && in_array($status, $statuses, true) ? $status : null,
        ];
    }

    /**
     * Timeline traceability (lot atau serial) terurut `moved_at ASC, id ASC`.
     *
     * @return Collection<int, StockMovementLot>
     */
    protected function traceTimeline(string $foreignKey, int $id, string $extraRelation): Collection
    {
        return StockMovementLot::query()
            ->where("stock_movement_lots.{$foreignKey}", $id)
            ->join('stock_movements', 'stock_movements.id', '=', 'stock_movement_lots.stock_movement_id')
            ->orderBy('stock_movements.moved_at')
            ->orderBy('stock_movement_lots.id')
            ->select('stock_movement_lots.*')
            ->with(['stockMovement.warehouse:id,code,name', $extraRelation])
            ->get();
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

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return;
        }

        // Baris tidak ada dan milik cabang lain sama-sama 404 (tanpa oracle eksistensi).
        // Gudang `branch_id = null` lolos ke validasi dan ditolak 422 wms.warehouse_branch_missing.
        $warehouse = Warehouse::query()->whereKey($id)->first(['id', 'branch_id']);

        if ($warehouse === null || ($warehouse->branch_id !== null && (int) $warehouse->branch_id !== $allowedBranchId)) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Produk private milik cabang lain -> 404 seragam (sama seperti pencarian barcode).
     * Produk global (`branch_id` null) tetap bisa dipakai.
     */
    protected function ensureProductInScope(mixed $productId): void
    {
        $id = $this->parsePositiveId($productId);

        if ($id === null) {
            return;
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return;
        }

        // Baris tidak ada dan produk private cabang lain sama-sama 404; produk global (`branch_id` null) tetap lolos.
        $product = Product::query()->whereKey($id)->first(['id', 'branch_id']);

        if ($product === null || ($product->branch_id !== null && (int) $product->branch_id !== $allowedBranchId)) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Produk milik perusahaan lain -> 404 seragam (#1181). Produk yang tidak ada dibiarkan jatuh ke validasi.
     * Produk global tanpa cabang tetap terikat `company_id` (baris legacy NULL = perusahaan default).
     */
    protected function ensureProductInCompanyScope(Request $request, mixed $productId): void
    {
        $id = $this->parsePositiveId($productId);

        if ($id === null || ! Product::query()->whereKey($id)->exists()) {
            return;
        }

        $inCompany = Product::query()
            ->whereKey($id)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->exists();

        if (! $inCompany) {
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
