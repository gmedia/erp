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
            'existing_customer_id' => 'nullable|integer|exists:customers,id',
            'create_opportunity' => 'nullable|boolean',
            'opportunity_title' => 'nullable|string|max:255',
            'expected_amount' => 'nullable|numeric|min:0|max:999999999999.99|decimal:0,2',
        ];
    }
}
