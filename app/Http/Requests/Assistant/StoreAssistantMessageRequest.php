<?php

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreAssistantMessageRequest extends FormRequest
{
    public const MAX_CONTENT_LENGTH = 4000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:' . self::MAX_CONTENT_LENGTH],
            'page_context' => ['sometimes', 'nullable', 'array', 'max:20'],
            'page_context.*' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // Non-kosong setelah trim: "   " ditolak walau lolos rule string/required.
                if (trim((string) $this->input('content')) === '' && ! $validator->errors()->has('content')) {
                    $validator->errors()->add('content', 'The content field is required.');
                }
            },
        ];
    }

    public function content(): string
    {
        return trim((string) $this->validated('content'));
    }

    /**
     * @return array<string, string>|null
     */
    public function pageContext(): ?array
    {
        $context = $this->validated('page_context');

        return is_array($context) ? $context : null;
    }
}
