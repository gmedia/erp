<?php

namespace App\Http\Requests\CashFlowForecast;

use App\Models\CashFlowForecastAdjustment;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Ubah penyesuaian proyeksi (partial PUT). Cabang record diperiksa di authorize() SEBELUM validasi:
 * record cabang lain -> 404; record global / pemindahan ke cabang lain oleh user ber-cabang -> 403.
 */
class UpdateCashFlowForecastAdjustmentRequest extends AbstractCashFlowForecastAdjustmentRequest
{
    public function authorize(): bool
    {
        /** @var CashFlowForecastAdjustment|null $adjustment */
        $adjustment = $this->route('cash_flow_forecast_adjustment');

        $this->authorizeBranchScope($adjustment);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->adjustmentRules(isCreate: false);
    }
}
