<?php

namespace App\Http\Requests\Assistant;

use App\Services\Assistant\AssistantAdminUsageService;
use Illuminate\Foundation\Http\FormRequest;

class AssistantAdminUsageRequest extends FormRequest
{
    public const DEFAULT_DAYS = 30;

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
            'days' => [
                'sometimes',
                'integer',
                'min:' . AssistantAdminUsageService::MIN_DAYS,
                'max:' . AssistantAdminUsageService::MAX_DAYS,
            ],
        ];
    }

    public function days(): int
    {
        return (int) $this->validated('days', self::DEFAULT_DAYS);
    }
}
