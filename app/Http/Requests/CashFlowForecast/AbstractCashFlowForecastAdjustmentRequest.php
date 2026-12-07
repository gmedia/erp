<?php

namespace App\Http\Requests\CashFlowForecast;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CashFlowForecastAdjustment;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Aturan bersama penyesuaian proyeksi arus kas (T3B-PR3, #1047).
 *
 * - Nominal: string desimal ketat (tanpa notasi ilmiah `1e5`), maksimal 13 digit bulat + 2 desimal.
 * - Tanggal: `date_format:Y-m-d` (tanpa parsing bebas yang menerima tanggal cacat).
 */
abstract class AbstractCashFlowForecastAdjustmentRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function adjustmentRules(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'branch_id' => ['bail', 'nullable', $this->branchIdRule(), 'exists:branches,id'],
            'scenario' => ['bail', ...$required, 'string', Rule::in(CashFlowForecastAdjustment::SCENARIOS)],
            'direction' => ['bail', ...$required, 'string', Rule::in(CashFlowForecastAdjustment::DIRECTIONS)],
            'category' => ['bail', ...$required, 'string', Rule::in(CashFlowForecastAdjustment::CATEGORIES)],
            'expected_date' => ['bail', ...$required, 'string', 'date_format:Y-m-d'],
            'currency' => ['bail', 'sometimes', 'nullable', 'string', 'size:3', 'regex:/\A[A-Z]{3}\z/'],
            'amount' => [
                'bail',
                ...$required,
                'string',
                'regex:/\A\d{1,13}(\.\d{1,2})?\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    // Dijalankan hanya setelah regex lolos (bail), sehingga bccomp() menerima desimal yang well-formed.
                    if (bccomp((string) $value, '0.00', 2) <= 0) {
                        $fail(__('cash_flow_forecast.amount_must_be_positive'));
                    }
                },
            ],
            'description' => ['bail', ...$required, 'string', 'max:255'],
            'is_active' => ['bail', 'sometimes', 'boolean'],
        ];
    }

    /**
     * Cabang harus bilangan bulat positif tanpa tanda/desimal/notasi ilmiah.
     */
    protected function branchIdRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null) {
                return;
            }

            if (is_int($value) && $value > 0) {
                return;
            }

            if (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1) {
                return;
            }

            $fail(__('cash_flow_forecast.branch_id_invalid'));
        };
    }

    /**
     * Kode `branch_id` bersih untuk dipakai setelah validasi: null atau integer positif.
     */
    protected function normalizedBranchId(mixed $value): ?int
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Cek cabang SEBELUM validasi payload (anti-oracle 422 lintas cabang).
     *
     * - Record ada: cabang lain -> 404; global (null) oleh user ber-cabang -> 403.
     * - Payload memindahkan/membuat ke cabang lain atau global -> 403.
     * - Store (`$requireBranch`): user ber-cabang wajib mengirim `branch_id` miliknya.
     */
    protected function authorizeBranchScope(?CashFlowForecastAdjustment $adjustment, bool $requireBranch = false): void
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return;
        }

        if ($adjustment !== null) {
            if ($adjustment->branch_id === null) {
                abort(403);
            }

            if ($adjustment->branch_id !== $allowedBranchId) {
                abort(404);
            }
        }

        if ($this->has('branch_id') || $requireBranch) {
            $requested = $this->normalizedBranchId($this->input('branch_id'));

            if ($requested !== $allowedBranchId) {
                abort(403);
            }
        }
    }
}
