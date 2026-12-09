<?php

namespace App\Http\Requests\Wms\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Models\SupplierBill;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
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
 * `2.0`, array, dan string berlebih digit. Cabang & gudang diperiksa di authorize() (404) SEBELUM
 * aturan lain. Aturan ID diberi `bail` agar array tidak pernah mencapai `Rule::exists`.
 */
trait ValidatesLandedCostPayload
{
    use HasSometimesArrayRules, HasSupportedCurrencyRules;

    /** Batas aman `decimal(15,2)` downstream (stock_movements.unit_cost, journal lines). */
    private const MAX_DECIMAL_TOTAL = '999999999999.99';

    protected function usesSometimes(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function landedCostRules(bool $partial): array
    {
        // Partial (PUT): kolom NOT NULL hanya divalidasi bila dikirim, tetapi tidak boleh null/kosong.
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'branch_id' => ['bail', ...$required, $this->positiveIntRule(), Rule::exists('branches', 'id')],
            'goods_receipt_id' => ['bail', ...$required, $this->positiveIntRule()],
            'cost_date' => [...$required, 'date_format:Y-m-d'],
            'allocation_method' => [...$required, 'string', Rule::in(LandedCost::ALLOCATION_METHODS)],
            'currency' => [$partial ? 'sometimes' : 'nullable', ...$this->supportedCurrencyRules()],
            'exchange_rate' => ['nullable', 'bail', 'regex:/\A\d{1,12}(\.\d{1,6})?\z/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => [...$required, 'array', 'min:1'],
            'lines.*.cost_type' => ['required', 'string', Rule::in(LandedCostLine::COST_TYPES)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['bail', 'required', 'string', 'regex:/\A\d{1,12}(\.\d{1,2})?\z/'],
            'lines.*.credit_account_id' => ['bail', 'required', $this->positiveIntRule(), $this->postableAccountRule()],
            'lines.*.supplier_id' => ['bail', 'nullable', $this->positiveIntRule(), Rule::exists('suppliers', 'id')],
            'lines.*.supplier_bill_id' => ['bail', 'nullable', $this->positiveIntRule(), $this->supplierBillExistsRule()],
        ];
    }

    /**
     * Integer positif polos: `^[1-9]\d*$` pada string (maks. 19 digit, tidak overflow), atau int > 0.
     * Menolak bool, float, array, dan notasi.
     */
    protected function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_int($value) && $value > 0) {
                return;
            }

            if (is_string($value)
                && preg_match('/\A[1-9]\d*\z/', $value) === 1
                && filter_var($value, FILTER_VALIDATE_INT) !== false
                && (int) $value > 0) {
                return;
            }

            $fail(__('wms.landed_cost_id_invalid'));
        };
    }

    /**
     * Supplier bill harus berada di cabang yang diizinkan user (scope sama dengan cabang payload).
     */
    protected function supplierBillExistsRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

            // Batas perusahaan aktif berlaku juga untuk view_all_branches (allowedBranchId null) (#1181).
            $query = SupplierBill::query()->whereKey($value);
            CompanyQueryScope::apply($query, $this->landedCostActiveCompanyId());

            if ($allowedBranchId !== null) {
                $query->where('branch_id', $allowedBranchId);
            }

            if (! $query->exists()) {
                $fail(__('wms.landed_cost_supplier_bill_not_found'));
            }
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
     * Gudang GR harus berada di cabang yang diizinkan. Satu-satunya pengecekan keberadaan GR:
     * GR asing / tidak ada keduanya menghasilkan 422 `wms.landed_cost_gr_not_found` yang seragam.
     * Dilewati bila `goods_receipt_id` sudah gagal validasi dasar (menghindari error ganda).
     */
    protected function assertGoodsReceiptVisible(Validator $validator, mixed $goodsReceiptId): void
    {
        if ($validator->errors()->has('goods_receipt_id')) {
            return;
        }

        if (! is_string($goodsReceiptId) && ! is_int($goodsReceiptId)) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);
        $receiptQuery = GoodsReceipt::query()->with('warehouse:id,branch_id');
        CompanyQueryScope::apply($receiptQuery, $this->landedCostActiveCompanyId());
        $receipt = $receiptQuery->find((int) $goodsReceiptId);

        $visible = $receipt !== null
            && ($allowedBranchId === null || (int) $receipt->warehouse->branch_id === $allowedBranchId);

        if (! $visible) {
            $validator->errors()->add('goods_receipt_id', __('wms.landed_cost_gr_not_found'));
        }
    }

    /**
     * Kurs (POST & PUT). Mata uang efektif: payload, lalu kurs/mata uang tersimpan (PUT), lalu IDR.
     * IDR wajib kurs tepat 1; mata uang asing wajib kurs > 0. Int/float JSON dinormalisasi ke string.
     */
    protected function assertFxRateConsistent(Validator $validator, ?LandedCost $current = null): void
    {
        if ($validator->errors()->hasAny(['currency', 'exchange_rate'])) {
            return;
        }

        $storedCurrency = $current instanceof LandedCost ? $current->currency : null;
        $currency = strtoupper((string) ($this->input('currency') ?? $storedCurrency ?? 'IDR'));
        $rate = $this->input('exchange_rate');

        if ($rate === null || $rate === '') {
            return;
        }

        if (is_int($rate) || is_float($rate)) {
            $rate = number_format((float) $rate, 6, '.', '');
        }

        if (! is_string($rate) || preg_match('/\A\d{1,12}(\.\d{1,6})?\z/', $rate) !== 1) {
            $validator->errors()->add('exchange_rate', __('wms.landed_cost_fx_rate_invalid'));

            return;
        }

        if ($currency === 'IDR' && bccomp($rate, '1', 6) !== 0) {
            $validator->errors()->add('exchange_rate', __('wms.landed_cost_fx_idr_must_be_one'));

            return;
        }

        if (bccomp($rate, '0', 6) <= 0) {
            $validator->errors()->add('exchange_rate', __('wms.landed_cost_fx_rate_invalid'));
        }
    }

    /**
     * Total biaya header (`total_cost` & `base_total_cost`) harus muat di `decimal(15,2)` downstream.
     * Partial PUT tanpa `lines` memakai nominal baris tersimpan; kurs efektif ikut dipertimbangkan
     * agar `base_total_cost` (decimal(18,2)) dan `unit_cost`/jurnal (decimal(15,2)) tidak overflow.
     */
    protected function assertTotalsWithinLimit(Validator $validator, ?LandedCost $current = null): void
    {
        if ($validator->errors()->hasAny(['lines', 'lines.*.amount', 'currency', 'exchange_rate'])) {
            return;
        }

        $amounts = $this->effectiveLineAmounts($current);

        if ($amounts === []) {
            return;
        }

        $storedCurrency = $current instanceof LandedCost ? $current->currency : null;
        $currency = strtoupper((string) ($this->input('currency') ?? $storedCurrency ?? 'IDR'));
        $rate = $this->effectiveFxRate($currency, $current);

        $total = '0.00';
        $baseTotal = '0.00';

        foreach ($amounts as $amount) {
            $total = bcadd($total, $amount, 2);

            if ($rate !== null) {
                $baseTotal = bcadd($baseTotal, bcadd(bcmul($amount, $rate, 6), '0.005', 2), 2);
            }
        }

        $exceedsTotal = bccomp($total, self::MAX_DECIMAL_TOTAL, 2) > 0;
        $exceedsBase = $rate !== null && bccomp($baseTotal, self::MAX_DECIMAL_TOTAL, 2) > 0;

        if ($exceedsTotal || $exceedsBase) {
            $validator->errors()->add('lines', __('wms.landed_cost_total_exceeds_limit'));
        }
    }

    /**
     * Perusahaan aktif request (user view_all_branches tanpa view_all_companies tetap terkunci pada perusahaannya).
     */
    private function landedCostActiveCompanyId(): ?int
    {
        return app(CompanyScopeResolver::class)->resolve($this);
    }

    /**
     * Nominal baris: dari payload `lines` bila dikirim, atau dari baris tersimpan (partial PUT).
     *
     * @return list<string>
     */
    private function effectiveLineAmounts(?LandedCost $current): array
    {
        $lines = $this->input('lines');

        if (is_array($lines)) {
            return collect($lines)
                ->pluck('amount')
                ->filter(fn (mixed $amount): bool => is_string($amount))
                ->values()
                ->all();
        }

        if (! $current instanceof LandedCost) {
            return [];
        }

        return $current->lines()->pluck('amount')->map(fn (mixed $amount): string => (string) $amount)->values()->all();
    }

    /**
     * Kurs efektif untuk pengecekan batas. Null bila di-resolve otomatis di Action (dicek ulang di sana).
     */
    private function effectiveFxRate(string $currency, ?LandedCost $current): ?string
    {
        if ($currency === 'IDR') {
            return '1.000000';
        }

        $rate = $this->input('exchange_rate');

        if ($rate !== null && $rate !== '') {
            return bcadd((string) $rate, '0', 6);
        }

        if ($current instanceof LandedCost && $currency === $current->currency) {
            return bcadd((string) $current->exchange_rate, '0', 6);
        }

        return null;
    }
}
