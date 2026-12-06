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

                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->validateNumberUniqueness($validator);
            },
        ];
    }

    /**
     * Nomor faktur unik per (cabang, arah, replacement_sequence). Pengecekan dilakukan di sini,
     * bukan lewat rules(), agar cabang & arah sudah diketahui dan tidak pernah HTTP 500 akibat
     * unique index saat input lain sudah gagal. Subclass menyediakan scope via scopeForNumberUniqueness().
     */
    protected function validateNumberUniqueness(Validator $validator): void
    {
        $number = $this->input('tax_invoice_number');

        if (! is_string($number) || $number === '') {
            return;
        }

        $scope = $this->scopeForNumberUniqueness();

        if ($scope === null) {
            return;
        }

        $exists = TaxInvoice::query()
            ->where('branch_id', $scope['branch_id'])
            ->where('direction', $scope['direction'])
            ->where('replacement_sequence', $scope['replacement_sequence'])
            ->where('tax_invoice_number', $number)
            ->when($scope['ignore_id'] !== null, fn ($query) => $query->whereKeyNot($scope['ignore_id']))
            ->exists();

        if ($exists) {
            $validator->errors()->add('tax_invoice_number', __('tax_invoices.number_already_used'));
        }
    }

    /**
     * @return array{branch_id: int, direction: string, replacement_sequence: int, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        return null;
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
            'tax_exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'dpp_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppn_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppnbm_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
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
