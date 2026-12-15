<?php

namespace App\Http\Requests\FieldSales;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\FieldSales\Concerns\AssertsFieldSalesVisitScope;
use App\Support\Uploads\UploadTokenRule;

/**
 * Validasi lampiran foto kunjungan Field Sales (T6C-FS-PR2, #1457).
 * Berkas hanya diterima lewat token chunk upload ber-purpose `field_sales_visit_photo`.
 */
class AttachFieldSalesVisitPhotoRequest extends AuthorizedFormRequest
{
    use AssertsFieldSalesVisitScope;

    public const UPLOAD_PURPOSE = 'field_sales_visit_photo';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'upload_id' => ['required', 'bail', 'string', 'size:26', new UploadTokenRule(self::UPLOAD_PURPOSE)],
            'taken_at' => ['nullable', 'date'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->assertRouteVisitInScope();
    }
}
