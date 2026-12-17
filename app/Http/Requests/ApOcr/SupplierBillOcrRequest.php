<?php

namespace App\Http\Requests\ApOcr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi gabungan endpoint AP OCR (T8A-PR3b, #1650).
 *
 * Route store tidak memiliki parameter model; route create-draft-bill memiliki
 * parameter `supplierBillOcrJob`, sehingga aturan dipilih dari konteks route.
 */
class SupplierBillOcrRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->route('supplierBillOcrJob') !== null) {
            return [
                'supplier_id' => ['nullable', 'integer', 'min:1'],
                'purchase_order_id' => ['nullable', 'integer', 'min:1'],
                'bill_date' => ['nullable', 'date'],
                'due_date' => ['nullable', 'date'],
                'currency' => ['nullable', ...$this->supportedCurrencyRules()],
            ];
        }

        return [
            'upload_id' => ['required', 'string', new UploadTokenRule('supplier_bill_ocr_document')],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
