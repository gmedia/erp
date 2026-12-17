<?php

namespace App\Models;

use App\Exceptions\ApiErrorException;
use App\Models\Concerns\HasPublicUlid;
use App\Services\CustomFields\CustomFieldEntityLocator;
use App\Services\CustomFields\CustomFieldFormulaEvaluator;
use Database\Factories\CustomFieldDefinitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Definisi field kustom bertipe per perusahaan dan entity (T6A-PR1, #1413; v2 #1637). Metadata saja:
 * tidak ada tabel dinamis dan tidak ada eksekusi kode dari pengguna. `entity` dan `type` dibatasi
 * konstanta di sini. Dependensi formula/lookup/visibilitas divalidasi acyclic saat disimpan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $entity
 * @property string $code
 * @property string $label
 * @property string $type
 * @property array<int|string, mixed>|null $options
 * @property array<string, mixed>|null $validation
 * @property array<string, mixed>|null $visibility_rule
 * @property bool $required
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 *
 * @method static \Database\Factories\CustomFieldDefinitionFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CustomFieldDefinition extends Model
{
    /** @use HasFactory<CustomFieldDefinitionFactory> */
    use HasFactory, HasPublicUlid;

    public const TYPE_TEXT = 'text';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DECIMAL = 'decimal';

    public const TYPE_DATE = 'date';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_SELECT = 'select';

    public const TYPE_RELATION = 'relation';

    public const TYPE_MULTI_SELECT = 'multi_select';

    public const TYPE_LOOKUP = 'lookup';

    public const TYPE_CALCULATED = 'calculated';

    /**
     * Tipe field yang didukung. Di luar daftar ini ditolak sebelum disimpan.
     *
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_NUMBER,
        self::TYPE_DECIMAL,
        self::TYPE_DATE,
        self::TYPE_BOOLEAN,
        self::TYPE_SELECT,
        self::TYPE_RELATION,
        self::TYPE_MULTI_SELECT,
        self::TYPE_LOOKUP,
        self::TYPE_CALCULATED,
    ];

    /**
     * Entity yang boleh menerima field kustom (whitelist tertutup). Nama ini dipakai sebagai nilai kolom
     * `entity`, bukan nama tabel, sehingga tidak ada identifier tabel dari input pengguna.
     *
     * @var list<string>
     */
    public const ENTITIES = [
        'customers',
        'suppliers',
        'products',
        'employees',
        'assets',
        'goods_receipts',
        'delivery_orders',
        'purchase_orders',
        'sales_orders',
        'customer_invoices',
        'supplier_bills',
        'projects',
        'production_orders',
        'crm_leads',
        'journal_entries',
    ];

    /**
     * Entity yang boleh menjadi target tipe `relation` (sama dengan whitelist entity di atas).
     *
     * @var list<string>
     */
    public const RELATION_ENTITIES = self::ENTITIES;

    /**
     * Pola kode field: huruf kecil, angka, underscore; 2–60 karakter.
     */
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{1,59}$/';

    /**
     * Kunci `validation` yang diizinkan per tipe. Tipe lain tidak boleh membawa `validation`.
     *
     * @var array<string, list<string>>
     */
    private const TYPE_VALIDATION_KEYS = [
        self::TYPE_TEXT => ['min_length', 'max_length'],
        self::TYPE_NUMBER => ['min', 'max'],
        self::TYPE_DECIMAL => ['min', 'max', 'decimal_places'],
        self::TYPE_DATE => ['min_date', 'max_date'],
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'entity',
        'code',
        'label',
        'type',
        'options',
        'validation',
        'visibility_rule',
        'required',
        'is_active',
        'sort_order',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'options' => 'array',
        'validation' => 'array',
        'visibility_rule' => 'array',
        'required' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Validasi kontrak tipe/opsi/validation/visibility_rule yang dipakai API dan impor definisi.
     * Kesalahan bentuk dikembalikan sebagai map field => translation keys; pelanggaran keamanan
     * (formula tidak valid / atribut lookup terlarang) dilempar sebagai 422 ber-error_code.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     *
     * @throws ApiErrorException
     */
    public static function contractErrors(array $data, ?self $current = null, ?int $companyId = null): array
    {
        $type = $data['type'] ?? $current?->type;

        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            return [];
        }

        $options = array_key_exists('options', $data)
            ? $data['options']
            : ($current !== null ? $current->options : []);
        $options = is_array($options) ? $options : [];
        $validation = array_key_exists('validation', $data)
            ? $data['validation']
            : ($current !== null ? $current->validation : null);
        $errors = [];

        $allowedOptions = match ($type) {
            self::TYPE_SELECT, self::TYPE_MULTI_SELECT => ['values'],
            self::TYPE_RELATION => ['entity'],
            self::TYPE_LOOKUP => ['source_field_code', 'target_attribute'],
            self::TYPE_CALCULATED => ['formula', 'scale'],
            default => [],
        };

        if (array_diff(array_keys($options), $allowedOptions) !== []) {
            $errors['options'][] = 'custom_fields.options_not_allowed_for_type';
        }

        $errors = array_merge($errors, self::optionContractErrors($type, $options, $data, $current, $companyId));

        if ($validation !== null) {
            if (! is_array($validation)) {
                $errors['validation'][] = 'custom_fields.validation_key_not_allowed';
            } else {
                $allowed = self::TYPE_VALIDATION_KEYS[$type] ?? [];

                if (array_diff(array_keys($validation), $allowed) !== []) {
                    $errors['validation'][] = 'custom_fields.validation_key_not_allowed';
                } elseif (! self::validationValuesAreScalar($validation)) {
                    $errors['validation'][] = 'custom_fields.validation_value_invalid';
                }
            }
        }

        $rule = array_key_exists('visibility_rule', $data)
            ? $data['visibility_rule']
            : ($current !== null ? $current->visibility_rule : null);
        $ruleErrors = self::visibilityRuleErrors($rule);

        if ($ruleErrors !== []) {
            $errors['visibility_rule'] = $ruleErrors;
        }

        return $errors;
    }

    protected static function booted(): void
    {
        static::saving(function (self $definition): void {
            $definition->assertDependencyGraphAcyclic();
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     *
     * @throws ApiErrorException
     */
    private static function optionContractErrors(
        string $type,
        array $options,
        array $data,
        ?self $current,
        ?int $companyId,
    ): array {
        $errors = [];

        if ($type === self::TYPE_SELECT || $type === self::TYPE_MULTI_SELECT) {
            $values = $options['values'] ?? null;

            if (! is_array($values) || $values === []) {
                $errors['options'][] = $type === self::TYPE_MULTI_SELECT
                    ? 'custom_fields.options_required_for_multi_select'
                    : 'custom_fields.options_required_for_select';
            } else {
                foreach ($values as $value) {
                    if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 150) {
                        $errors['options'][] = 'custom_fields.options_value_invalid';
                        break;
                    }
                }
            }

            return $errors;
        }

        if ($type === self::TYPE_RELATION) {
            $target = $options['entity'] ?? null;

            if (! is_string($target) || ! in_array($target, self::RELATION_ENTITIES, true)) {
                $errors['options.entity'][] = 'custom_fields.relation_entity_invalid';
            }

            return $errors;
        }

        if ($type === self::TYPE_LOOKUP) {
            return self::lookupContractErrors($options, $data, $current, $companyId);
        }

        if ($type === self::TYPE_CALCULATED) {
            $formula = $options['formula'] ?? null;

            if (! is_string($formula) || ! app(CustomFieldFormulaEvaluator::class)->isValid($formula)) {
                throw ApiErrorException::translated(422, 'custom_fields.invalid_formula', 'custom_fields.invalid_formula');
            }

            $scale = $options['scale'] ?? null;

            if ($scale !== null && (! is_int($scale) || $scale < 0 || $scale > 6)) {
                $errors['options.scale'][] = 'custom_fields.formula_scale_invalid';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     *
     * @throws ApiErrorException
     */
    private static function lookupContractErrors(array $options, array $data, ?self $current, ?int $companyId): array
    {
        $errors = [];
        $source = $options['source_field_code'] ?? null;
        $attribute = $options['target_attribute'] ?? null;
        $sourceValid = is_string($source) && preg_match(self::CODE_PATTERN, $source) === 1;

        if (! $sourceValid) {
            $errors['options.source_field_code'][] = 'custom_fields.lookup_source_invalid';
        }

        if (! is_string($attribute) || preg_match('/^[a-z][a-z0-9_]{0,59}$/', $attribute) !== 1) {
            $errors['options.target_attribute'][] = 'custom_fields.lookup_attribute_invalid';
            $attribute = null;
        }

        $entity = $data['entity'] ?? $current?->entity;

        if (! $sourceValid || ! is_string($attribute) || $companyId === null || ! is_string($entity)) {
            return $errors;
        }

        $sourceDefinition = self::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('code', $source)
            ->first();

        if (! $sourceDefinition instanceof self || $sourceDefinition->type !== self::TYPE_RELATION) {
            $errors['options.source_field_code'][] = 'custom_fields.lookup_source_invalid';

            return $errors;
        }

        $targetEntity = is_array($sourceDefinition->options) ? ($sourceDefinition->options['entity'] ?? null) : null;

        if (! is_string($targetEntity) || ! in_array($targetEntity, self::ENTITIES, true)) {
            $errors['options.source_field_code'][] = 'custom_fields.lookup_source_invalid';

            return $errors;
        }

        if (! CustomFieldEntityLocator::isLookupAttributeAllowed($targetEntity, $attribute)) {
            throw ApiErrorException::translated(422, 'custom_fields.disallowed_lookup_attribute', 'custom_fields.disallowed_lookup_attribute');
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function visibilityRuleErrors(mixed $rule): array
    {
        if ($rule === null) {
            return [];
        }

        if (! is_array($rule)) {
            return ['custom_fields.visibility_rule_invalid'];
        }

        if (array_diff(array_keys($rule), ['field_code', 'operator', 'value']) !== []) {
            return ['custom_fields.visibility_rule_invalid'];
        }

        $fieldCode = $rule['field_code'] ?? null;
        $operator = $rule['operator'] ?? null;

        if (! is_string($fieldCode) || preg_match(self::CODE_PATTERN, $fieldCode) !== 1) {
            return ['custom_fields.visibility_rule_invalid'];
        }

        if (! is_string($operator) || ! in_array($operator, ['eq', 'neq', 'in', 'truthy', 'falsy'], true)) {
            return ['custom_fields.visibility_rule_invalid'];
        }

        if ($operator === 'in') {
            return is_array($rule['value'] ?? null) ? [] : ['custom_fields.visibility_rule_invalid'];
        }

        if (($operator === 'eq' || $operator === 'neq') && ! array_key_exists('value', $rule)) {
            return ['custom_fields.visibility_rule_invalid'];
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $validation
     */
    private static function validationValuesAreScalar(array $validation): bool
    {
        foreach ($validation as $value) {
            if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
                return false;
            }
        }

        return true;
    }

    private static function nodeKey(string $entity, string $code): string
    {
        return $entity . '|' . $code;
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>|null  $visibilityRule
     * @return list<string>
     */
    private static function dependencyCodes(string $type, array $options, ?array $visibilityRule): array
    {
        $dependencies = [];

        if ($type === self::TYPE_CALCULATED) {
            $formula = $options['formula'] ?? null;

            if (is_string($formula) && preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $formula, $matches) > 0) {
                $dependencies = [...$dependencies, ...$matches[1]];
            }
        }

        if ($type === self::TYPE_LOOKUP) {
            $source = $options['source_field_code'] ?? null;

            if (is_string($source) && $source !== '') {
                $dependencies[] = $source;
            }
        }

        $visibilityField = $visibilityRule['field_code'] ?? null;

        if (is_string($visibilityField) && $visibilityField !== '') {
            $dependencies[] = $visibilityField;
        }

        return array_values(array_unique($dependencies));
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Tolak siklus dependensi (calculated/lookup/visibility_rule) per perusahaan di bawah lock.
     *
     * @throws ApiErrorException
     */
    private function assertDependencyGraphAcyclic(): void
    {
        $companyId = (int) $this->company_id;

        if ($companyId < 1 || $this->entity === '' || $this->code === '') {
            return;
        }

        Cache::lock('cf_defs:' . $companyId, 10)->block(10, function () use ($companyId): void {
            $graph = [];

            $existing = self::query()
                ->where('company_id', $companyId)
                ->get(['id', 'entity', 'code', 'type', 'options', 'visibility_rule']);

            foreach ($existing as $definition) {
                if ($this->exists && (int) $definition->id === (int) $this->id) {
                    continue;
                }

                $graph[self::nodeKey((string) $definition->entity, (string) $definition->code)] = self::dependencyCodes(
                    (string) $definition->type,
                    is_array($definition->options) ? $definition->options : [],
                    is_array($definition->visibility_rule) ? $definition->visibility_rule : null,
                );
            }

            $graph[self::nodeKey($this->entity, $this->code)] = self::dependencyCodes(
                (string) $this->type,
                is_array($this->options) ? $this->options : [],
                is_array($this->visibility_rule) ? $this->visibility_rule : null,
            );

            /** @var array<string, int> $state */
            $state = [];
            $visit = function (string $node) use (&$visit, &$state, $graph): void {
                if (($state[$node] ?? 0) === 1) {
                    throw ApiErrorException::translated(422, 'custom_fields.circular_dependency', 'custom_fields.circular_dependency');
                }

                if (($state[$node] ?? 0) === 2) {
                    return;
                }

                $state[$node] = 1;
                [$entity] = explode('|', $node, 2);

                foreach ($graph[$node] ?? [] as $dependency) {
                    $dependencyNode = self::nodeKey($entity, $dependency);

                    if (isset($graph[$dependencyNode])) {
                        $visit($dependencyNode);
                    }
                }

                $state[$node] = 2;
            };

            foreach (array_keys($graph) as $node) {
                $visit((string) $node);
            }
        });
    }
}
