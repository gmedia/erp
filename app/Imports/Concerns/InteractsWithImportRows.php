<?php

namespace App\Imports\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

trait InteractsWithImportRows
{
    /** @var array<string, true> Identity keys already persisted from earlier rows of this file. */
    protected array $claimedImportKeys = [];

    /**
     * `scope` (opsional) membatasi lookup, mis. ke perusahaan aktif agar baris impor tidak bisa merujuk data perusahaan lain.
     *
     * @param  array<string, array{model: class-string<Model>, key?: string, scope?: callable}>  $configs
     * @return array<string, Collection>
     */
    protected function preloadLookupMaps(array $configs): array
    {
        $lookups = [];

        foreach ($configs as $property => $config) {
            $query = $config['model']::query();

            if (isset($config['scope'])) {
                $config['scope']($query);
            }

            $lookups[$property] = $query->pluck('id', $config['key'] ?? 'name');
        }

        return $lookups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $configs
     * @return array<string, mixed>|null
     */
    protected function resolveLookupAssignments(array $rowData, int $rowNumber, array $configs): ?array
    {
        $resolvedValues = [];

        foreach ($configs as $config) {
            $source = $config['source'];
            $required = $config['required'] ?? true;
            $value = $rowData[$source] ?? null;
            $resolvedId = $this->resolveLookupId(
                $config['lookup'],
                $value,
                $rowNumber,
                $source,
                $config['entity'],
                $required
            );

            $lookupFailed = $required
                ? $resolvedId === null
                : ! empty($value) && $resolvedId === null;

            if ($lookupFailed) {
                if ($config['incrementSkippedOnFailure'] ?? false) {
                    $this->skippedCount++;
                }

                return null;
            }

            $resolvedValues[$config['target'] ?? $source] = $resolvedId;
        }

        return $resolvedValues;
    }

    /**
     * Tolak menimpa record milik perusahaan lain yang bentrok pada kunci unik global (mis. `asset_code`, `email`).
     * Record tanpa `company_id` (legacy) dianggap milik perusahaan default. `$companyId` null = tanpa batasan.
     */
    protected function assertExistingInCompany(?Model $existing, ?int $companyId, string $label, string $value): void
    {
        if ($companyId === null || $existing === null) {
            return;
        }

        $existingCompanyId = $existing->getAttribute('company_id');
        $existingCompanyId = $existingCompanyId !== null
            ? (int) $existingCompanyId
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($existingCompanyId !== $companyId) {
            throw new RuntimeException($label . " '" . $value . "' is already in use.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rowToArray(mixed $row): array
    {
        return is_array($row) ? $row : $row->toArray();
    }

    /**
     * @param  array<string, string|array<int, string>>  $rules
     * @param  array<int, array<string, mixed>>  $lookupConfigs
     * @param  callable(array<string, mixed>, array<string, mixed>): void  $operation
     */
    protected function processImportCollection(
        Collection $rows,
        array $rules,
        array $lookupConfigs,
        callable $operation,
        bool $incrementSkippedOnValidation = false,
        bool $incrementSkippedOnError = false,
        ?callable $identityKey = null
    ): void {
        $this->claimedImportKeys = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $rowData = $this->rowToArray($row);

            if (! $this->validateImportRow($rowData, $rowNumber, $rules, $incrementSkippedOnValidation)) {
                continue;
            }

            $resolvedLookups = $this->resolveLookupAssignments($rowData, $rowNumber, $lookupConfigs);
            if ($resolvedLookups === null) {
                continue;
            }

            if ($identityKey !== null) {
                [$keyLabel, $keyValue] = $identityKey($rowData);

                if (! $this->claimImportKey($keyLabel . '=' . $keyValue)) {
                    $this->recordDuplicateKeyError($rowNumber, $keyLabel, (string) $keyValue);

                    continue;
                }
            }

            $this->performImportUpsert(
                $rowNumber,
                function () use ($operation, $rowData, $resolvedLookups): void {
                    $operation($rowData, $resolvedLookups);
                },
                $incrementSkippedOnError
            );
        }
    }

    /**
     * @param  array<string, string|array<int, string>>  $rules
     */
    protected function validateImportRow(
        mixed $row,
        int $rowNumber,
        array $rules,
        bool $incrementSkippedOnFailure = false
    ): bool {
        $validator = Validator::make($this->rowToArray($row), $rules);

        if (! $validator->fails()) {
            return true;
        }

        $this->recordValidationErrors($validator, $rowNumber);

        if ($incrementSkippedOnFailure) {
            $this->skippedCount++;
        }

        return false;
    }

    /**
     * @param  callable(): mixed  $operation
     */
    protected function performImportUpsert(
        int $rowNumber,
        callable $operation,
        bool $incrementSkippedOnError = false,
    ): void {
        try {
            $operation();
            $this->importedCount++;
        } catch (Throwable $exception) {
            $this->recordSystemError($rowNumber, $exception);

            if ($incrementSkippedOnError) {
                $this->skippedCount++;
            }
        }
    }

    protected function recordValidationErrors(ValidatorContract $validator, int $rowNumber): void
    {
        foreach ($validator->errors()->all() as $error) {
            $this->errors[] = [
                'row' => $rowNumber,
                'field' => 'Validation',
                'message' => $error,
            ];
        }
    }

    protected function recordLookupError(int $rowNumber, string $field, string $entity, mixed $value): void
    {
        $this->errors[] = [
            'row' => $rowNumber,
            'field' => $field,
            'message' => $entity . " '" . $value . "' not found.",
        ];
    }

    /**
     * Claim an identity key for this file. Returns false when an earlier row
     * in the same file already used the key, so the duplicate is reported
     * instead of silently overwriting the earlier row.
     */
    protected function claimImportKey(string $key): bool
    {
        if (isset($this->claimedImportKeys[$key])) {
            return false;
        }

        $this->claimedImportKeys[$key] = true;

        return true;
    }

    protected function recordDuplicateKeyError(int $rowNumber, string $keyLabel, string $keyValue): void
    {
        $this->errors[] = [
            'row' => $rowNumber,
            'field' => 'Duplicate',
            'message' => $keyLabel . " '" . $keyValue . "' already appears in an earlier row of this file.",
        ];
        $this->skippedCount++;
    }

    protected function recordSystemError(int $rowNumber, Throwable $exception): void
    {
        $this->errors[] = [
            'row' => $rowNumber,
            'field' => 'System',
            'message' => __('import_rows.save_failed', ['detail' => $exception->getMessage()]),
        ];
    }

    protected function resolveLookupId(
        Collection $lookup,
        mixed $value,
        int $rowNumber,
        string $field,
        string $entity,
        bool $required = true
    ): mixed {
        if (empty($value)) {
            return $required ? $this->missingLookupValue($rowNumber, $field, $entity) : null;
        }

        $resolvedId = $lookup->get($value);
        if ($resolvedId !== null) {
            return $resolvedId;
        }

        $this->recordLookupError($rowNumber, $field, $entity, $value);

        return null;
    }

    protected function missingLookupValue(int $rowNumber, string $field, string $entity): null
    {
        $this->recordLookupError($rowNumber, $field, $entity, '');

        return null;
    }
}
