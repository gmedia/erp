<?php

namespace App\Http\Requests\Kontrabon;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi pengakuan Kontrabon (T7B1-PR3, #1582).
 */
class AcknowledgeKontrabonRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'receipt_date' => ['required', 'date'],
            'agreed_due_date' => ['required', 'date'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['recipient_name', 'reference_number'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $this->merge([$field => trim($value)]);
            }
        }
    }
}
