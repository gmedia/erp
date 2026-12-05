<?php

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;

class AssistantStreamRequest extends FormRequest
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
            'after' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    public function afterSeq(): int
    {
        return (int) $this->validated('after', 0);
    }
}
