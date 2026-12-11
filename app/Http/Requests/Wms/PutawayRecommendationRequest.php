<?php

namespace App\Http\Requests\Wms;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi permintaan rekomendasi bin putaway (T5C1-PR2, #1310).
 *
 * Kuantitas dan metrik per unit divalidasi sebagai desimal non-negatif lalu diproses BCMath
 * oleh RecommendPutawayBinsAction. `quantity` wajib > 0; nilai kosong tidak pernah masuk bcmath.
 * Gudang route-bound milik perusahaan atau cabang lain ditolak 404 di authorize() SEBELUM validasi.
 */
class PutawayRecommendationRequest extends AuthorizedFormRequest
{
    /**
     * Gudang route-bound milik perusahaan lain atau cabang lain -> 404 SEBELUM validasi (anti-IDOR).
     */
    public function authorize(): bool
    {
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
        return [
            // Tanpa `exists:` lintas tenant: keberadaan/scope produk & lot ditegakkan controller
            // dengan 404/422 seragam, sehingga id perusahaan lain tidak menjadi oracle keberadaan.
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'numeric', $this->positiveDecimalRule(4)],
            'product_lot_id' => ['nullable', 'integer', 'min:1'],
            'unit_weight_kg' => ['nullable', 'numeric', $this->nonNegativeDecimalRule(4)],
            'unit_volume_m3' => ['nullable', 'numeric', $this->nonNegativeDecimalRule(6)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function positiveDecimalRule(int $scale): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($scale): void {
            $normalized = $this->normalizeDecimal($value, $scale);

            if ($normalized === null || bccomp($normalized, '0', $scale) <= 0) {
                $fail('The :attribute must be a decimal number greater than zero.');
            }
        };
    }

    /**
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function nonNegativeDecimalRule(int $scale): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($scale): void {
            if ($value === null || $value === '') {
                return;
            }

            if ($this->normalizeDecimal($value, $scale) === null) {
                $fail('The :attribute must be a non-negative decimal number.');
            }
        };
    }

    private function normalizeDecimal(mixed $value, int $scale): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || $value === '' || preg_match('/^\d+(\.\d+)?$/', $value) !== 1) {
            return null;
        }

        return bcadd($value, '0', $scale);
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
