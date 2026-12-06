<?php

namespace App\Http\Requests\Tax;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\TaxInvoice;
use Illuminate\Contracts\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan input Faktur Pajak bersama (create, replace, nota retur).
 *
 * Identitas NPWP/NIK/NITKU bersifat nullable agar pelanggan lama (v1.4.0) tidak rusak.
 * `after()` menghentikan pengecekan bila ada error field agar tidak pernah HTTP 500.
 *
 * `authorize()` memeriksa cabang record `{tax_invoice}` SEBELUM `rules()` berjalan,
 * sehingga payload tidak valid dari cabang lain tetap 404 (bukan 422) dan tidak
 * membocorkan keberadaan record.
 */
abstract class TaxInvoiceRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;

    public function authorize(): bool
    {
        $taxInvoice = $this->route('tax_invoice');

        if ($taxInvoice instanceof TaxInvoice) {
            $allowedBranchId = $this->resolveBranchScope(null);

            if ($allowedBranchId !== null && (int) $taxInvoice->branch_id !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }
        }

        return true;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->validateTaxFormat($validator);
            },
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function commonRules(): array
    {
        return [
            'tax_invoice_number' => ['required', 'string', 'max:64'],
            'transaction_code' => ['nullable', 'string', 'max:16'],
            'tax_date' => ['required', 'date'],
            'tax_exchange_rate' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'dpp_idr' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'ppn_idr' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'ppnbm_idr' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'counterparty_npwp_16' => ['nullable', 'string'],
            'counterparty_nik' => ['nullable', 'string'],
            'counterparty_nitku_22' => ['nullable', 'string'],
            'counterparty_address' => ['nullable', 'string'],
        ];
    }

    /**
     * Format digit identitas bila diisi: NPWP 16, NIK 16, NITKU 22.
     */
    protected function validateTaxFormat(Validator $validator): void
    {
        $checks = [
            'counterparty_npwp_16' => 16,
            'counterparty_nik' => 16,
            'counterparty_nitku_22' => 22,
        ];

        foreach ($checks as $field => $length) {
            $value = $this->input($field);

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_string($value) || ! preg_match('/^\d{' . $length . '}$/', $value)) {
                $validator->errors()->add($field, __('tax_invoices.identity_digits', ['length' => $length]));
            }
        }
    }
}
