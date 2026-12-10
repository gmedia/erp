<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Requests\Pos\V1\Concerns\AssertsPosRouteScope;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi unggahan bukti bayar POS fase kedua (T6C-POS-PR7, #1256).
 */
class AttachPosPaymentProofRequest extends FormRequest
{
    use AssertsPosRouteScope;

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
            'upload_id' => ['required', 'bail', 'string', 'max:64', new UploadTokenRule('pos_payment_proof')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->assertPosPaymentInScope();
    }
}
