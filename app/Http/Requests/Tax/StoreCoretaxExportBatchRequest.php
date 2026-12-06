<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CoretaxExportTemplate;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Permintaan batch ekspor Coretax. Templat dikirim sebagai ULID (kunci URL publik), bukan id.
 * Gerbang U6 ditegakkan di controller/resolver, bukan di sini.
 */
class StoreCoretaxExportBatchRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer', 'min:1'],
            'export_type' => ['required', 'string', Rule::in(CoretaxExportTemplate::EXPORT_TYPES)],
            // Terima id numerik (integer JSON atau string digit dari AsyncSelect) atau ULID 26 karakter.
            'coretax_export_template_id' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                $isNumericId = (is_int($value) && $value >= 1)
                    || (is_string($value) && ctype_digit($value) && (int) $value >= 1);
                $isUlid = is_string($value) && strlen($value) === 26;

                if (! $isNumericId && ! $isUlid) {
                    $fail(__('coretax_export.template_id_invalid'));
                }
            }],
            'tax_period_month' => ['required', 'integer', 'between:1,12'],
            'tax_period_year' => ['required', 'integer', 'between:2000,2100'],
            'is_simulation' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validatedPayload(): array
    {
        $validated = $this->validated();

        return [
            ...$validated,
            'branch_id' => (int) $validated['branch_id'],
            'tax_period_month' => (int) $validated['tax_period_month'],
            'tax_period_year' => (int) $validated['tax_period_year'],
            'is_simulation' => (bool) ($validated['is_simulation'] ?? false),
        ];
    }
}
