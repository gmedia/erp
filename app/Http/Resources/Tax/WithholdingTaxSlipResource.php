<?php

namespace App\Http\Resources\Tax;

use App\Models\WithholdingTaxSlip;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON memuat `id` (FK numerik) dan `ulid` (kunci URL publik).
 *
 * @mixin WithholdingTaxSlip
 */
class WithholdingTaxSlipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'branch_id' => $this->branch_id,
            'company_id' => $this->company_id,
            'direction' => $this->direction,
            'slip_number' => $this->slip_number,
            'slip_date' => $this->slip_date->toDateString(),
            'tax_period_month' => $this->tax_period_month,
            'tax_period_year' => $this->tax_period_year,
            'tax_rule_id' => $this->tax_rule_id,
            'tax_rule' => $this->whenLoaded('taxRule', fn () => [
                'id' => $this->taxRule->id,
                'ulid' => $this->taxRule->ulid,
                'code' => $this->taxRule->code,
                'name' => $this->taxRule->name,
            ]),
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ]),
            'account_id' => $this->account_id,
            'customer_invoice_id' => $this->customer_invoice_id,
            'supplier_bill_id' => $this->supplier_bill_id,
            'ar_receipt_id' => $this->ar_receipt_id,
            'ap_payment_id' => $this->ap_payment_id,
            'counterparty_name' => $this->counterparty_name,
            'counterparty_npwp_16' => $this->counterparty_npwp_16,
            'counterparty_nik' => $this->counterparty_nik,
            'counterparty_nitku_22' => $this->counterparty_nitku_22,
            'dpp_amount' => $this->dpp_amount,
            'rate_percent_snapshot' => $this->rate_percent_snapshot,
            'withholding_amount' => $this->withholding_amount,
            'currency' => $this->currency,
            'tax_exchange_rate' => $this->tax_exchange_rate,
            'withholding_amount_idr' => $this->withholding_amount_idr,
            'status' => $this->status,
            'coretax_export_batch_id' => $this->coretax_export_batch_id,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
