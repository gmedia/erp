<?php

namespace App\Http\Requests\Tax;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\WithholdingTaxSlip;
use Illuminate\Contracts\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan input Bukti Potong PPh bersama (create & update).
 *
 * `authorize()` memeriksa cabang record `{withholding_tax_slip}` SEBELUM rules() berjalan,
 * sehingga payload tidak valid dari cabang lain tetap 404 (bukan 422) tanpa membocorkan keberadaan.
 */
abstract class WithholdingTaxSlipRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;

    public function authorize(): bool
    {
        $slip = $this->route('withholding_tax_slip');

        if ($slip instanceof WithholdingTaxSlip) {
            $allowedBranchId = $this->resolveBranchScope(null);

            if ($allowedBranchId !== null && (int) $slip->branch_id !== $allowedBranchId) {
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

                $this->validateNumberUniqueness($validator);
            },
        ];
    }

    /**
     * Nomor bukti potong unik per (cabang, arah). Dicek di sini agar cabang & arah sudah diketahui.
     */
    protected function validateNumberUniqueness(Validator $validator): void
    {
        $number = $this->input('slip_number');

        if (! is_string($number) || $number === '') {
            return;
        }

        $scope = $this->scopeForNumberUniqueness();

        if ($scope === null) {
            return;
        }

        $exists = WithholdingTaxSlip::query()
            ->where('branch_id', $scope['branch_id'])
            ->where('direction', $scope['direction'])
            ->where('slip_number', $number)
            ->when($scope['ignore_id'] !== null, fn ($query) => $query->whereKeyNot($scope['ignore_id']))
            ->exists();

        if ($exists) {
            $validator->errors()->add('slip_number', __('withholding_tax.slip_number_taken'));
        }
    }

    /**
     * @return array{branch_id: int, direction: string, ignore_id: int|null}|null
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
            'slip_number' => ['required', 'string', 'max:64'],
            'slip_date' => ['required', 'date'],
            'tax_period_month' => ['nullable', 'integer', 'between:1,12'],
            'tax_period_year' => ['nullable', 'integer', 'between:2000,2100'],
            'tax_rule_id' => ['required', 'integer', 'min:1', 'exists:tax_rules,id'],
            'account_id' => ['nullable', 'integer', 'min:1', 'exists:accounts,id'],
            'rate_percent_snapshot' => ['nullable', 'numeric', 'min:0', 'max:9999.9999', 'decimal:0,4'],
            'dpp_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'currency' => ['nullable', 'string', 'size:3'],
            'tax_exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'counterparty_name' => ['required', 'string', 'max:255'],
            'counterparty_npwp_16' => ['nullable', 'string'],
            'counterparty_nik' => ['nullable', 'string'],
            'counterparty_nitku_22' => ['nullable', 'string'],
            'customer_invoice_id' => ['nullable', 'integer', 'min:1'],
            'supplier_bill_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
