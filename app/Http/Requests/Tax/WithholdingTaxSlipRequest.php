<?php

namespace App\Http\Requests\Tax;

use App\Models\WithholdingTaxSlip;

/**
 * Aturan input Bukti Potong PPh bersama (create & update).
 *
 * Authorize, after(), uniqueness, dan format NPWP/NIK/NITKU diwarisi dari AbstractTaxDocumentRequest.
 */
abstract class WithholdingTaxSlipRequest extends AbstractTaxDocumentRequest
{
    protected function taxDocumentRouteKey(): string
    {
        return 'withholding_tax_slip';
    }

    protected function numberField(): string
    {
        return 'slip_number';
    }

    protected function documentModelClass(): string
    {
        return WithholdingTaxSlip::class;
    }

    protected function numberTakenMessage(): string
    {
        return __('withholding_tax.slip_number_taken');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function commonRules(): array
    {
        return [
            'slip_number' => ['required', 'string', 'max:64'],
            'slip_date' => ['required', 'date'],
            // Masa pajak harus berpasangan: bulan tanpa tahun (atau sebaliknya) ambigu.
            'tax_period_month' => ['nullable', 'integer', 'between:1,12', 'required_with:tax_period_year'],
            'tax_period_year' => ['nullable', 'integer', 'between:2000,2100', 'required_with:tax_period_month'],
            'tax_rule_id' => ['required', 'integer', 'min:1', 'exists:tax_rules,id'],
            'account_id' => ['nullable', 'integer', 'min:1', 'exists:accounts,id'],
            'rate_percent_snapshot' => ['nullable', 'numeric', 'min:0', 'max:9999.9999', 'decimal:0,4'],
            'dpp_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'currency' => ['nullable', 'string', 'size:3'],
            'tax_exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'counterparty_name' => ['required', 'string', 'max:255'],
            'counterparty_npwp_16' => ['nullable', 'string', 'max:16'],
            'counterparty_nik' => ['nullable', 'string', 'max:16'],
            'counterparty_nitku_22' => ['nullable', 'string', 'max:22'],
            'customer_invoice_id' => ['nullable', 'integer', 'min:1'],
            'supplier_bill_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
