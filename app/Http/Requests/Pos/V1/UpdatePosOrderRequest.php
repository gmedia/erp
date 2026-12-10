<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Requests\Pos\V1\Concerns\AssertsPosRouteScope;
use App\Http\Requests\Pos\V1\Concerns\HasPosOrderRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi pembaruan baris open bill POS native (T6C-POS-PR7, #1256).
 */
class UpdatePosOrderRequest extends FormRequest
{
    use AssertsPosRouteScope, HasPosOrderRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->posOrderFieldsRules(), $this->posOrderItemRules());
    }

    protected function prepareForValidation(): void
    {
        $this->assertPosOrderInScope();
    }
}
