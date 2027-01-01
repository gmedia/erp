<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Account;
use App\Models\ManagementPerformanceMeasure;
use App\Services\Accounting\IncomeStatementCategoryResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ManagementPerformanceMeasureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        $current = $this->route('managementPerformanceMeasure');
        $uniqueCode = Rule::unique('management_performance_measures', 'code')
            ->where(fn ($query) => $query->where('company_id', $companyId));

        if ($current instanceof ManagementPerformanceMeasure) {
            $uniqueCode->ignore($current->id);
        }

        return [
            'code' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/', $uniqueCode],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'base_subtotal' => ['required', 'string', Rule::in(ManagementPerformanceMeasure::BASE_SUBTOTALS)],
            'adjustments' => ['required', 'array', 'min:1', 'max:50'],
            'adjustments.*.label' => ['required', 'string', 'max:150'],
            'adjustments.*.sign' => ['required', 'string', Rule::in(ManagementPerformanceMeasure::SIGNS)],
            'adjustments.*.account_codes' => ['required', 'array', 'min:1', 'max:100'],
            'adjustments.*.account_codes.*' => ['required', 'string', 'max:50', 'distinct'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('adjustments')) {
                    return;
                }

                $adjustments = $this->input('adjustments');

                if (! is_array($adjustments)) {
                    return;
                }

                $allCodes = [];

                foreach ($adjustments as $item) {
                    if (! is_array($item) || ! is_array($item['account_codes'] ?? null)) {
                        continue;
                    }

                    foreach ($item['account_codes'] as $code) {
                        if (is_string($code) && $code !== '') {
                            $allCodes[$code] = true;
                        }
                    }
                }

                if ($allCodes === []) {
                    return;
                }

                $validCodes = Account::query()
                    ->whereHas('coaVersion', fn ($query) => $query->where('status', 'active'))
                    ->whereIn('type', IncomeStatementCategoryResolver::ACCOUNT_TYPES)
                    ->where('is_active', true)
                    ->whereIn('code', array_keys($allCodes))
                    ->pluck('code')
                    ->flip()
                    ->all();

                foreach ($adjustments as $index => $item) {
                    if (! is_array($item) || ! is_array($item['account_codes'] ?? null)) {
                        continue;
                    }

                    $invalid = [];

                    foreach ($item['account_codes'] as $code) {
                        if (is_string($code) && $code !== '' && ! isset($validCodes[$code])) {
                            $invalid[] = $code;
                        }
                    }

                    if ($invalid !== []) {
                        $validator->errors()->add(
                            "adjustments.{$index}.account_codes",
                            __('psak118.mpm.validation.invalid_account_codes', [
                                'codes' => implode(', ', $invalid),
                            ]),
                        );
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $adjustments = $this->input('adjustments');

        if (is_array($adjustments)) {
            $normalized = [];

            foreach ($adjustments as $item) {
                if (! is_array($item)) {
                    $normalized[] = $item;

                    continue;
                }

                $codes = $item['account_codes'] ?? [];

                $normalized[] = [
                    ...$item,
                    'label' => is_string($item['label'] ?? null) ? trim($item['label']) : ($item['label'] ?? null),
                    'account_codes' => is_array($codes)
                        ? array_values(array_map(
                            static fn (mixed $code): mixed => is_string($code) ? trim($code) : $code,
                            $codes,
                        ))
                        : $codes,
                ];
            }

            $this->merge(['adjustments' => $normalized]);
        }

        if (is_string($this->input('code'))) {
            $this->merge(['code' => trim($this->string('code')->toString())]);
        }

        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->string('name')->toString())]);
        }

        if (is_string($this->input('description'))) {
            $trimmed = trim($this->string('description')->toString());
            $this->merge(['description' => $trimmed === '' ? null : $trimmed]);
        }
    }
}
