<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Requests\Pos\V1\Concerns\AssertsPosRouteScope;
use App\Http\Requests\Pos\V1\Concerns\HasPosPaymentRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi pelunasan / split payment POS native (T6C-POS-PR7, #1256).
 */
class ConfirmPosPaymentRequest extends FormRequest
{
    use AssertsPosRouteScope, HasPosPaymentRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->posPaymentRules(), [
            'initiate_only' => ['nullable', 'boolean'],
            'paid_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
        ]);
    }

    protected function prepareForValidation(): void
    {
        $this->assertPosOrderInScope();
    }
}
