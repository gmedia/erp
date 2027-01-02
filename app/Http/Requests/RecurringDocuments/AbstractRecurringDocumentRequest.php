<?php

namespace App\Http\Requests\RecurringDocuments;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentLine;
use App\Models\TaxRule;
use App\Services\Tax\LineTaxSnapshotCalculator;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class AbstractRecurringDocumentRequest extends AuthorizedFormRequest
{
    use HasCompanyUniqueRules;
    use HasSometimesArrayRules;
    use HasSupportedCurrencyRules;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $document = $this->route('recurringDocument');
        $ignoreId = $document instanceof RecurringDocument ? $document->id : null;

        return [
            'branch_id' => $this->withSometimes([
                'bail', 'required', StrictPositiveInt::rule(), 'exists:branches,id',
            ]),
            'document_type' => $this->withSometimes([
                'bail', 'required', Rule::in(RecurringDocument::DOCUMENT_TYPES),
            ]),
            'code' => $this->withSometimes([
                'nullable',
                'string',
                'max:60',
                $this->uniqueWithinCompany('recurring_documents', 'code', $ignoreId),
            ]),
            'name' => $this->withSometimes(['bail', 'required', 'string', 'max:200']),
            'customer_id' => $this->withSometimes([
                'bail', 'nullable', StrictPositiveInt::rule(), 'exists:customers,id',
            ]),
            'supplier_id' => $this->withSometimes([
                'bail', 'nullable', StrictPositiveInt::rule(), 'exists:suppliers,id',
            ]),
            'currency' => $this->withSometimes(['nullable', ...$this->supportedCurrencyRules()]),
            'exchange_rate' => $this->withSometimes(['nullable', 'numeric', 'gt:0', 'decimal:0,6']),
            'payment_term_days' => $this->withSometimes(['nullable', 'integer', 'min:0', 'max:3650']),
            'frequency' => $this->withSometimes([
                'bail', 'required', Rule::in(RecurringDocument::FREQUENCIES),
            ]),
            'interval_count' => $this->withSometimes(['nullable', 'integer', 'min:1', 'max:120']),
            'start_date' => $this->withSometimes(['bail', 'required', 'date_format:Y-m-d']),
            'end_date' => $this->withSometimes(['nullable', 'date_format:Y-m-d']),
            'next_run_date' => $this->withSometimes(['bail', 'required', 'date_format:Y-m-d']),
            'max_occurrences' => $this->withSometimes(['nullable', 'integer', 'min:1', 'max:100000']),
            'generation_mode' => $this->withSometimes([
                'nullable', Rule::in(RecurringDocument::GENERATION_MODES),
            ]),
            'notes' => $this->withSometimes(['nullable', 'string', 'max:5000']),
            'lines' => $this->itemsRules(),
            'lines.*.product_id' => ['nullable', StrictPositiveInt::rule(), 'exists:products,id'],
            'lines.*.account_id' => [
                $this->lineRequiredRule(),
                StrictPositiveInt::rule(),
                'exists:accounts,id',
                $this->postableAccountRule(),
            ],
            'lines.*.unit_id' => ['nullable', StrictPositiveInt::rule(), 'exists:units,id'],
            'lines.*.description' => [$this->lineRequiredRule(), 'string', 'max:255'],
            'lines.*.quantity' => [$this->lineRequiredRule(), 'numeric', 'gt:0'],
            'lines.*.unit_price' => [$this->lineRequiredRule(), 'numeric', 'min:0'],
            'lines.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_rule_id' => ['nullable', StrictPositiveInt::rule(), 'exists:tax_rules,id'],
            'lines.*.tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $document = $this->route('recurringDocument');
            $existing = $document instanceof RecurringDocument ? $document : null;
            $input = $this->all();

            $type = array_key_exists('document_type', $input)
                ? $this->input('document_type')
                : $existing?->document_type;
            $typeChanged = $existing !== null && is_string($type) && $type !== $existing->document_type;

            $customerId = array_key_exists('customer_id', $input)
                ? $this->input('customer_id')
                : ($typeChanged ? null : $existing?->customer_id);
            $supplierId = array_key_exists('supplier_id', $input)
                ? $this->input('supplier_id')
                : ($typeChanged ? null : $existing?->supplier_id);

            if ($type === RecurringDocument::TYPE_CUSTOMER_INVOICE) {
                if ($customerId === null || $customerId === '') {
                    $validator->errors()->add('customer_id', __('recurring_document.customer_required'));
                }

                if ($supplierId !== null && $supplierId !== '') {
                    $validator->errors()->add('supplier_id', __('recurring_document.supplier_not_allowed'));
                }
            } elseif ($type === RecurringDocument::TYPE_SUPPLIER_BILL) {
                if ($supplierId === null || $supplierId === '') {
                    $validator->errors()->add('supplier_id', __('recurring_document.supplier_required'));
                }

                if ($customerId !== null && $customerId !== '') {
                    $validator->errors()->add('customer_id', __('recurring_document.customer_not_allowed'));
                }
            }

            $startDate = array_key_exists('start_date', $input)
                ? $this->input('start_date')
                : $existing?->start_date?->toDateString();
            $endDate = array_key_exists('end_date', $input)
                ? $this->input('end_date')
                : $existing?->end_date?->toDateString();

            if (
                is_string($startDate)
                && is_string($endDate)
                && $endDate !== ''
                && $endDate < $startDate
            ) {
                $validator->errors()->add('end_date', __('recurring_document.invalid_period'));
            }

            $this->validateLineTaxRules(
                $validator,
                $type,
                $existing,
                $typeChanged,
                array_key_exists('lines', $input),
            );
        }];
    }

    abstract protected function usesSometimes(): bool;

    private function lineRequiredRule(): string
    {
        return $this->usesSometimes() ? 'required_with:lines' : 'required';
    }

    private function validateLineTaxRules(
        Validator $validator,
        mixed $type,
        ?RecurringDocument $existing,
        bool $typeChanged,
        bool $linesProvided,
    ): void {
        if (! in_array($type, RecurringDocument::DOCUMENT_TYPES, true)) {
            return;
        }

        $lines = $this->input('lines');

        if ($linesProvided) {
            if (! is_array($lines)) {
                return;
            }

            $sourceLines = $lines;
        } elseif ($existing !== null && $typeChanged) {
            $sourceLines = $existing->lines()
                ->get(['id', 'tax_rule_id'])
                ->map(static fn (RecurringDocumentLine $line): array => ['tax_rule_id' => $line->tax_rule_id])
                ->all();
        } else {
            return;
        }

        $ids = [];

        foreach ($sourceLines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            $attribute = "lines.{$index}.tax_rule_id";
            $raw = $line['tax_rule_id'] ?? null;

            if ($raw === null || $raw === '' || $validator->errors()->has($attribute)) {
                continue;
            }

            $id = StrictPositiveInt::coerce($raw);

            if ($id !== null) {
                $ids[$index] = $id;
            }
        }

        if ($ids === []) {
            return;
        }

        $rules = TaxRule::query()
            ->whereKey(array_values(array_unique($ids)))
            ->get()
            ->keyBy('id');
        $direction = $type === RecurringDocument::TYPE_CUSTOMER_INVOICE
            ? LineTaxSnapshotCalculator::OUTPUT_VAT_TYPE
            : LineTaxSnapshotCalculator::INPUT_VAT_TYPE;
        $lineTax = app(LineTaxSnapshotCalculator::class);

        foreach ($ids as $index => $id) {
            $attribute = "lines.{$index}.tax_rule_id";
            $rule = $rules->get($id);

            if (! $rule instanceof TaxRule) {
                continue;
            }

            if (! $lineTax->supportsDirection($rule, $direction)) {
                $validator->errors()->add(
                    $attribute,
                    __('recurring_document.tax_rule_direction_invalid'),
                );

                continue;
            }

            if (
                $type === RecurringDocument::TYPE_CUSTOMER_INVOICE
                && ! $rule->isConsultantApproved()
            ) {
                $validator->errors()->add(
                    $attribute,
                    __('recurring_document.tax_rule_u6_required'),
                );
            }
        }
    }
}
