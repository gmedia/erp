<?php

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;

class StoreAssistantConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'page_context' => ['sometimes', 'nullable', 'array', 'max:20'],
            'page_context.*' => ['nullable', 'string', 'max:255'],
        ];
    }
}
