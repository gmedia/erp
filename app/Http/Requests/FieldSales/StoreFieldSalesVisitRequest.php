<?php

namespace App\Http\Requests\FieldSales;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\FieldSales\Concerns\AssertsFieldSalesVisitScope;
use App\Support\Validation\StrictPositiveInt;

/**
 * Validasi check-in kunjungan Field Sales (T6C-FS-PR2, #1457).
 * Consent wajib (`accepted`), koordinat dalam rentang valid, dan rujukan pelanggan/prospek
 * memakai integer positif murni agar tidak ada parser differential.
 */
class StoreFieldSalesVisitRequest extends AuthorizedFormRequest
{
    use AssertsFieldSalesVisitScope;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id'],
            'sales_user_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:users,id'],
            'customer_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:customers,id'],
            'crm_lead_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:crm_leads,id'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'check_in_at' => ['nullable', 'date'],
            'check_in_lat' => ['required', 'numeric', 'between:-90,90'],
            'check_in_lng' => ['required', 'numeric', 'between:-180,180'],
            'check_in_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'consent_given' => ['required', 'accepted'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->assertPayloadBranchInScope($this->input('branch_id'));
    }
}
