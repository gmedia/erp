<?php

namespace App\Http\Requests\CashFlowForecast;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Buat penyesuaian proyeksi. Otorisasi cabang di authorize() (SEBELUM validasi):
 * user ber-cabang wajib mengirim `branch_id` cabangnya sendiri; global (null) atau cabang lain -> 403.
 */
class StoreCashFlowForecastAdjustmentRequest extends AbstractCashFlowForecastAdjustmentRequest
{
    public function authorize(): bool
    {
        $this->authorizeBranchScope(null, requireBranch: true);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->adjustmentRules(isCreate: true);
    }
}
