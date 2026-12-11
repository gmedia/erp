<?php

namespace App\Http\Requests\ApDisbursementBatches;

use App\Services\Banking\BankDisbursementExportManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApDisbursementBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_bank_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'export_driver' => [
                'nullable',
                'string',
                'max:50',
                Rule::in(app(BankDisbursementExportManager::class)->driverKeys()),
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ap_payment_id' => ['required', 'integer', 'distinct', 'exists:ap_payments,id'],
            'items.*.beneficiary_name' => ['required', 'string', 'max:255'],
            'items.*.beneficiary_bank_code' => ['nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z]+$/'],
            'items.*.beneficiary_account_number' => [
                'required',
                'string',
                'max:50',
                'regex:/^[0-9A-Za-z][0-9A-Za-z .\-]*$/',
            ],
            'items.*.reference_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
