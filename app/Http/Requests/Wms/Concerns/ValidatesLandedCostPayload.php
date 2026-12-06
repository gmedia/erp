<?php

namespace App\Http\Requests\Wms\Concerns;

use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan payload bersama landed cost (T2B-PR7, #1015). Dipakai StoreLandedCostRequest dan
 * UpdateLandedCostRequest agar aturan tidak terduplikasi (SonarCloud).
 *
 * Anti-bypass: ID wajib bilangan bulat positif polos (`positiveIntRule`), menolak `true`, `"+2"`,
 * `2.0`, dan array. Cabang & gudang diperiksa di authorize() (404) SEBELUM aturan lain.
 */
trait ValidatesLandedCostPayload
{
    use HasSometimesArrayRules, HasSupportedCurrencyRules;

    protected function usesSometimes(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function landedCostRules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'branch_id' => [$required, $this->positiveIntRule(), Rule::exists('branches', 'id')],
            'goods_receipt_id' => [$required, $this->positiveIntRule(), Rule::exists('goods_receipts', 'id')],
            'cost_date' => [$required, 'date_format:Y-m-d'],
            'allocation_method' => [$required, 'string', Rule::in(LandedCost::ALLOCATION_METHODS)],
            'currency' => [$partial ? 'sometimes' : 'nullable', ...$this->supportedCurrencyRules()],
            'exchange_rate' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,6})?$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => [$required, 'array', 'min:1'],
            'lines.*.cost_type' => ['required', 'string', Rule::in(LandedCostLine::COST_TYPES)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'lines.*.credit_account_id' => ['required', $this->positiveIntRule(), $this->postableAccountRule()],
            'lines.*.supplier_id' => ['nullable', $this->positiveIntRule(), Rule::exists('suppliers', 'id')],
            'lines.*.supplier_bill_id' => ['nullable', $this->positiveIntRule(), Rule::exists('supplier_bills', 'id')],
        ];
    }

    /**
     * Integer positif polos: `^[1-9]\d*$` pada string, atau int > 0. Menolak bool, float, array, notasi.
     */
    protected function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_int($value) && $value > 0) {
                return;
            }

            if (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1) {
                return;
            }

            $fail(__('wms.landed_cost_id_invalid'));
        };
    }

    /**
     * Cabang harus berada di cabang yang diizinkan user; 404 seragam sebelum aturan lain.
     */
    protected function ensureBranchInAllowedScope(mixed $branchId): void
    {
        if (! is_int($branchId) && ! (is_string($branchId) && ctype_digit($branchId))) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

        if ($allowedBranchId === null) {
            return;
        }

        if ((int) $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Gudang GR harus berada di cabang yang diizinkan. Gudang di luar cabang user menghasilkan
     * 422 `wms.landed_cost_gr_not_found` yang seragam dengan GR yang tidak ada (tanpa oracle).
     */
    protected function assertGoodsReceiptVisible(Validator $validator, mixed $goodsReceiptId): void
    {
        if (! is_string($goodsReceiptId) && ! is_int($goodsReceiptId)) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);
        $receipt = GoodsReceipt::query()->with('warehouse:id,branch_id')->find((int) $goodsReceiptId);

        $visible = $receipt !== null
            && ($allowedBranchId === null || (int) $receipt->warehouse->branch_id === $allowedBranchId);

        if (! $visible) {
            $validator->errors()->add('goods_receipt_id', __('wms.landed_cost_gr_not_found'));
        }
    }
}
