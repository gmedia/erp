<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;

class ConvertCrmLeadRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Tanpa `exists:` unscoped: keberadaan dicek di ConvertLeadAction (respons seragam per cabang).
            'existing_customer_id' => 'nullable|integer|min:1',
            'create_opportunity' => 'nullable|boolean',
            'opportunity_title' => 'nullable|string|max:255',
            'expected_amount' => 'nullable|numeric|min:0|max:999999999999.99|decimal:0,2',
        ];
    }
}
