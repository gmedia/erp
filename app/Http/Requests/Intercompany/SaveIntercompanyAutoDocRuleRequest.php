<?php

namespace App\Http\Requests\Intercompany;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;

/**
 * Validasi aturan pairing dokumen otomatis antar perusahaan (#2310). Cakupan perusahaan dan
 * kepemilikan rujukan (supplier/customer/branch/warehouse) diperiksa controller SEBELUM validasi
 * agar rujukan perusahaan asing dijawab 403 seragam (anti-oracle 422 `exists`).
 */
class SaveIntercompanyAutoDocRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes';

        return [
            'buyer_company_id' => ['bail', $required, StrictPositiveInt::rule(), 'integer', 'exists:companies,id'],
            'seller_company_id' => ['bail', $required, StrictPositiveInt::rule(), 'integer', 'exists:companies,id'],
            'buyer_branch_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'integer', 'exists:branches,id'],
            'seller_branch_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'integer', 'exists:branches,id'],
            'buyer_supplier_id' => ['bail', $required, StrictPositiveInt::rule(), 'integer', 'exists:suppliers,id'],
            'seller_customer_id' => ['bail', $required, StrictPositiveInt::rule(), 'integer', 'exists:customers,id'],
            'buyer_warehouse_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'integer', 'exists:warehouses,id'],
            'seller_warehouse_id' => ['bail', 'sometimes', 'nullable', StrictPositiveInt::rule(), 'integer', 'exists:warehouses,id'],
            'is_enabled' => ['sometimes', 'boolean'],
            'auto_generate_so_from_po' => ['sometimes', 'boolean'],
            'auto_generate_bill_from_invoice' => ['sometimes', 'boolean'],
            'notes' => ['bail', 'sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor(true);
    }
}
