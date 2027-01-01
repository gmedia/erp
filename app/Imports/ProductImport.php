<?php

namespace App\Imports;

use App\Domain\Products\ProductVariantMatrix;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariantGroup;
use App\Models\Unit;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductImport extends CompanyMasterImport
{
    private const MAX_ATTRIBUTE_LENGTH = 50;

    /** @var array<int, ProductVariantGroup> */
    private array $groupsById = [];

    /** @var array<int, array<string, true>> */
    private array $claimedVariantKeys = [];

    /**
     * @var array{
     *     group: ProductVariantGroup|null,
     *     name?: string,
     *     codePrefix?: string,
     *     options: list<array{name: string, values: list<string>}>,
     *     optionsChanged?: bool,
     *     values: list<string>,
     *     key: string,
     * }|null
     */
    private ?array $pendingVariantPlan = null;

    public static function columns(): array
    {
        return [
            'code' => self::TEXT,
            'name' => self::TEXT,
            'description' => self::TEXT,
            'type' => self::OPTION,
            'category' => self::TEXT,
            'unit' => self::TEXT,
            'branch' => self::TEXT,
            'cost' => self::NUMBER,
            'selling_price' => self::NUMBER,
            'billing_model' => self::OPTION,
            'status' => self::OPTION,
            'notes' => self::TEXT,
            'variant_group' => self::TEXT,
            'variant_group_code' => self::TEXT,
            'variant_attributes' => self::TEXT,
        ];
    }

    protected function identityColumn(): string
    {
        return 'code';
    }

    /**
     * Sama dengan aturan formulir produk: kode produk bersama (tanpa perusahaan) juga tidak boleh dipakai lagi.
     */
    protected function identityIsTaken(array $row, array $lookups): bool
    {
        return Product::query()
            ->where('code', $row['code'])
            ->where(fn ($query) => $query->where('company_id', $this->companyId)->orWhereNull('company_id'))
            ->exists();
    }

    protected function rules(): array
    {
        $amount = ['required', 'numeric', 'min:0', 'max:' . self::MAX_AMOUNT];

        return [
            'code' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'type' => [
                'required',
                $this->optionRule(['raw_material', 'work_in_progress', 'finished_good', 'purchased_good', 'service']),
            ],
            'category' => ['required', 'string'],
            'unit' => ['required', 'string'],
            'branch' => ['nullable', 'string'],
            'cost' => $amount,
            'selling_price' => $amount,
            'billing_model' => ['required', $this->optionRule(['one_time', 'subscription', 'both'])],
            'status' => ['required', $this->optionRule(['active', 'inactive', 'discontinued'])],
            'notes' => ['nullable', 'string', 'max:10000'],
            'variant_group' => ['nullable', 'string', 'max:255'],
            'variant_group_code' => ['nullable', 'string', 'max:255'],
            'variant_attributes' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function lookups(): array
    {
        $maps = $this->preloadLookupMaps([
            'categories' => ['model' => ProductCategory::class],
            'units' => ['model' => Unit::class],
            'branches' => ['model' => Branch::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
        ]);

        return [
            $this->lookupConfig($maps['categories'], 'category', __('import_rows.entity_category'), 'product_category_id'),
            $this->lookupConfig($maps['units'], 'unit', __('import_rows.entity_unit'), 'unit_id'),
            $this->lookupConfig($maps['branches'], 'branch', __('import_rows.entity_branch'), 'branch_id', false),
        ];
    }

    protected function rejectRow(array $row, array $lookups): ?array
    {
        $this->pendingVariantPlan = null;

        $groupInput = $row['variant_group'] ?? null;
        $groupCode = $row['variant_group_code'] ?? null;
        $rawAttributes = $row['variant_attributes'] ?? null;

        if ($groupInput === null && $groupCode === null && $rawAttributes === null) {
            return null;
        }

        if ($groupInput === null) {
            return ['field' => 'variant_group', 'message' => __('import_rows.variant_group_required')];
        }

        if ($rawAttributes === null) {
            return ['field' => 'variant_attributes', 'message' => __('import_rows.variant_attributes_required')];
        }

        $parsed = $this->parseVariantAttributes((string) $rawAttributes);

        if ($parsed === null) {
            return ['field' => 'variant_attributes', 'message' => __('import_rows.variant_attributes_invalid')];
        }

        if (count($parsed) > ProductVariantMatrix::MAX_OPTIONS) {
            return [
                'field' => 'variant_attributes',
                'message' => __('import_rows.variant_too_many_options', ['max' => ProductVariantMatrix::MAX_OPTIONS]),
            ];
        }

        $parsedByFolded = [];

        foreach ($parsed as $attribute) {
            if (mb_strlen($attribute['name']) > self::MAX_ATTRIBUTE_LENGTH || mb_strlen($attribute['value']) > self::MAX_ATTRIBUTE_LENGTH) {
                return [
                    'field' => 'variant_attributes',
                    'message' => __('import_rows.variant_attribute_too_long', ['max' => self::MAX_ATTRIBUTE_LENGTH]),
                ];
            }

            $foldedName = ProductVariantMatrix::fold($attribute['name']);

            if (array_key_exists($foldedName, $parsedByFolded)) {
                return ['field' => 'variant_attributes', 'message' => __('import_rows.variant_option_duplicate')];
            }

            $parsedByFolded[$foldedName] = $attribute['value'];
        }

        $group = null;
        $groupInputString = (string) $groupInput;
        $groupCodeString = $groupCode !== null ? (string) $groupCode : null;

        if (Str::isUlid($groupInputString)) {
            $group = $this->findGroupByUlid($groupInputString);

            if ($group === null) {
                return [
                    'field' => 'variant_group',
                    'message' => __('import_rows.variant_group_not_found', ['value' => $groupInputString]),
                ];
            }

            if ($groupCodeString !== null && $group->code_prefix !== $groupCodeString) {
                return [
                    'field' => 'variant_group_code',
                    'message' => __('import_rows.variant_group_code_mismatch', [
                        'group' => $group->name,
                        'expected' => $group->code_prefix,
                    ]),
                ];
            }
        } else {
            [$group, $groupError] = $this->findGroupByName($groupInputString, $groupCodeString);

            if ($groupError !== null) {
                return $groupError;
            }
        }

        if ($group === null) {
            $options = array_map(
                static fn (array $attribute): array => [
                    'name' => $attribute['name'],
                    'values' => [$attribute['value']],
                ],
                $parsed,
            );
            $values = array_column($parsed, 'value');

            $this->pendingVariantPlan = [
                'group' => null,
                'name' => $groupInputString,
                'codePrefix' => $groupCodeString ?? (string) $row['code'],
                'options' => $options,
                'values' => $values,
                'key' => ProductVariantMatrix::key($values),
            ];

            return null;
        }

        return $this->planExistingGroupVariant($group, $parsedByFolded);
    }

    protected function createRecord(array $row, array $lookups): void
    {
        $plan = $this->pendingVariantPlan;
        $this->pendingVariantPlan = null;

        $savedGroup = DB::transaction(function () use ($row, $lookups, $plan): ?ProductVariantGroup {
            $variantColumns = [];
            $group = null;

            if ($plan !== null) {
                if ($plan['group'] === null) {
                    $group = ProductVariantGroup::query()->create([
                        'company_id' => $this->companyId,
                        'name' => $plan['name'],
                        'code_prefix' => $plan['codePrefix'],
                        'options' => $plan['options'],
                    ]);
                } else {
                    $group = $plan['group'];

                    if ($plan['optionsChanged'] ?? false) {
                        $group->update(['options' => $plan['options']]);
                    }
                }

                $variantColumns = [
                    'variant_group_id' => $group->id,
                    'variant_values' => $plan['values'],
                    'variant_key' => $plan['key'],
                ];
            }

            (new Product)->forceFill([
                'company_id' => $this->companyId,
                'code' => $row['code'],
                'name' => $row['name'],
                'description' => $row['description'],
                'type' => $row['type'],
                ...$lookups,
                'cost' => $row['cost'],
                'selling_price' => $row['selling_price'],
                'billing_model' => $row['billing_model'],
                'status' => $row['status'],
                'notes' => $row['notes'],
                ...$variantColumns,
            ])->save();

            return $group;
        });

        if ($savedGroup !== null && $plan !== null) {
            $this->groupsById[$savedGroup->id] = $savedGroup;
            $this->claimedVariantKeys[$savedGroup->id][$plan['key']] = true;
        }
    }

    /**
     * @return list<array{name: string, value: string}>|null
     */
    private function parseVariantAttributes(string $raw): ?array
    {
        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
                return null;
            }

            $attributes = [];

            foreach ($decoded as $name => $value) {
                if (! is_string($name) || (! is_string($value) && ! is_int($value) && ! is_float($value))) {
                    return null;
                }

                $cleanName = SpreadsheetArchiveGuard::sanitizeCellString(trim($name));
                $cleanValue = SpreadsheetArchiveGuard::sanitizeCellString(trim((string) $value));

                if ($cleanName === '' || $cleanValue === '') {
                    return null;
                }

                $attributes[] = ['name' => $cleanName, 'value' => $cleanValue];
            }

            return $attributes;
        }

        $separator = str_contains($trimmed, '|') ? '|' : ';';
        $attributes = [];

        foreach (explode($separator, $trimmed) as $segment) {
            $segment = trim($segment);

            if ($segment === '' || ! str_contains($segment, ':')) {
                return null;
            }

            [$name, $value] = explode(':', $segment, 2);
            $cleanName = SpreadsheetArchiveGuard::sanitizeCellString(trim($name));
            $cleanValue = SpreadsheetArchiveGuard::sanitizeCellString(trim($value));

            if ($cleanName === '' || $cleanValue === '') {
                return null;
            }

            $attributes[] = ['name' => $cleanName, 'value' => $cleanValue];
        }

        return $attributes;
    }

    private function findGroupByUlid(string $ulid): ?ProductVariantGroup
    {
        foreach ($this->groupsById as $cached) {
            if (strcasecmp($cached->ulid, $ulid) === 0) {
                return $cached;
            }
        }

        $query = ProductVariantGroup::query()->where('ulid', $ulid);
        CompanyQueryScope::apply($query, $this->companyId);
        $group = $query->first();

        if ($group !== null) {
            $this->groupsById[$group->id] = $group;
        }

        return $group;
    }

    /**
     * @return array{0: ProductVariantGroup|null, 1: array{field: string, message: string}|null}
     */
    private function findGroupByName(string $name, ?string $codePrefix): array
    {
        $query = ProductVariantGroup::query()->where('name', $name);
        CompanyQueryScope::apply($query, $this->companyId);

        if ($codePrefix !== null) {
            $exact = (clone $query)->where('code_prefix', $codePrefix)->first();

            if ($exact !== null) {
                $this->groupsById[$exact->id] = $exact;

                return [$exact, null];
            }
        }

        $group = $query->orderBy('id')->first();

        if ($group === null) {
            return [null, null];
        }

        if ($codePrefix !== null && $group->code_prefix !== $codePrefix) {
            return [
                null,
                [
                    'field' => 'variant_group_code',
                    'message' => __('import_rows.variant_group_code_mismatch', [
                        'group' => $group->name,
                        'expected' => $group->code_prefix,
                    ]),
                ],
            ];
        }

        $this->groupsById[$group->id] = $group;

        return [$group, null];
    }

    /**
     * @param  array<string, string>  $parsedByFolded
     * @return array{field: string, message: string}|null
     */
    private function planExistingGroupVariant(ProductVariantGroup $group, array $parsedByFolded): ?array
    {
        $groupOptions = $group->options;

        if (count($parsedByFolded) !== count($groupOptions)) {
            return $this->optionMismatchError($group);
        }

        $orderedValues = [];
        $updatedOptions = $groupOptions;
        $optionsChanged = false;

        foreach ($groupOptions as $index => $option) {
            $optionName = $option['name'];
            $foldedOption = ProductVariantMatrix::fold($optionName);

            if (! array_key_exists($foldedOption, $parsedByFolded)) {
                return $this->optionMismatchError($group);
            }

            $incomingValue = $parsedByFolded[$foldedOption];
            $foldedIncoming = ProductVariantMatrix::fold($incomingValue);
            $matchedExisting = null;

            foreach ($option['values'] as $existingValue) {
                if (ProductVariantMatrix::fold($existingValue) === $foldedIncoming) {
                    $matchedExisting = $existingValue;

                    break;
                }
            }

            if ($matchedExisting !== null) {
                $orderedValues[] = $matchedExisting;

                continue;
            }

            $updatedOptions[$index]['values'][] = $incomingValue;
            $optionsChanged = true;

            if (count($updatedOptions[$index]['values']) > ProductVariantMatrix::MAX_VALUES) {
                return [
                    'field' => 'variant_attributes',
                    'message' => __('import_rows.variant_too_many_values', [
                        'option' => $optionName,
                        'group' => $group->name,
                        'max' => ProductVariantMatrix::MAX_VALUES,
                    ]),
                ];
            }

            $orderedValues[] = $incomingValue;
        }

        $totalCombinations = array_product(array_map(
            static fn (array $option): int => count($option['values']),
            $updatedOptions,
        ));

        if ($totalCombinations > ProductVariantMatrix::MAX_COMBINATIONS) {
            return [
                'field' => 'variant_attributes',
                'message' => __('import_rows.variant_too_many_combinations', [
                    'group' => $group->name,
                    'max' => ProductVariantMatrix::MAX_COMBINATIONS,
                ]),
            ];
        }

        $variantKey = ProductVariantMatrix::key($orderedValues);

        if (isset($this->claimedVariantKeys[$group->id][$variantKey])
            || Product::query()->where('variant_group_id', $group->id)->where('variant_key', $variantKey)->exists()) {
            return [
                'field' => 'variant_attributes',
                'message' => __('import_rows.variant_combination_exists', [
                    'combination' => implode(' / ', $orderedValues),
                    'group' => $group->name,
                ]),
            ];
        }

        $this->pendingVariantPlan = [
            'group' => $group,
            'options' => $updatedOptions,
            'optionsChanged' => $optionsChanged,
            'values' => $orderedValues,
            'key' => $variantKey,
        ];

        return null;
    }

    /**
     * @return array{field: string, message: string}
     */
    private function optionMismatchError(ProductVariantGroup $group): array
    {
        return [
            'field' => 'variant_attributes',
            'message' => __('import_rows.variant_options_mismatch', [
                'group' => $group->name,
                'options' => implode(', ', array_column($group->options, 'name')),
            ]),
        ];
    }
}
