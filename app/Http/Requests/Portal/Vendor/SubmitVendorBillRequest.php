<?php

namespace App\Http\Requests\Portal\Vendor;

use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi pengajuan tagihan vendor (T5B-PR4, #1295).
 *
 * Tidak ada field berkas multipart: lampiran wajib berupa token chunk upload
 * (`attachment_upload_id`) yang divalidasi portal-aware oleh {@see UploadTokenRule}.
 * Nominal dikirim sebagai string desimal agar aritmetika BCMath tidak kehilangan presisi.
 */
class SubmitVendorBillRequest extends AuthorizedFormRequest
{
    private const DECIMAL_PATTERN = '/^\d{1,13}(\.\d{1,2})?$/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purchase_order_id' => ['required', 'integer', 'min:1'],
            'supplier_invoice_number' => ['required', 'string', 'max:255'],
            'supplier_invoice_date' => ['nullable', 'date'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attachment_upload_id' => [
                'required',
                'string',
                'size:26',
                new UploadTokenRule(SubmitVendorBillAction::ATTACHMENT_PURPOSE),
            ],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'string', 'regex:' . self::DECIMAL_PATTERN],
            'items.*.unit_price' => ['required', 'string', 'regex:' . self::DECIMAL_PATTERN],
            'items.*.discount_percent' => [
                'nullable',
                'string',
                'regex:' . self::DECIMAL_PATTERN,
                'numeric',
                'between:0,100',
            ],
            'items.*.tax_percent' => [
                'nullable',
                'string',
                'regex:' . self::DECIMAL_PATTERN,
                'numeric',
                'between:0,100',
            ],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
