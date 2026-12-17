<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Branch;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Master data cutover (`customers`, `suppliers`, `products`) — T7A-PR4, #1600.
 *
 * Record dibuat dalam lingkup `company_id` batch dan `branch_id` baris (cabang pertama perusahaan bila baris
 * tidak menyebut cabang), tanpa dampak GL. Setiap record tercatat di `migration_batch_records` (dengan kode
 * sumber sebagai `external_code`) agar dokumen terbuka dapat merujuknya dan rollback dapat membersihkannya.
 */
final class MasterRecordCommitter extends AbstractCutoverCommitter
{
    public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
    {
        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);

            match ($batch->entity_type) {
                MigrationPresetRegistry::ENTITY_CUSTOMERS => $this->createPartner(
                    CutoverPartnerProvisioner::KIND_CUSTOMER,
                    'customer_code',
                    $batch,
                    $context,
                    $row,
                    $payload,
                ),
                MigrationPresetRegistry::ENTITY_SUPPLIERS => $this->createPartner(
                    CutoverPartnerProvisioner::KIND_SUPPLIER,
                    'supplier_code',
                    $batch,
                    $context,
                    $row,
                    $payload,
                ),
                default => $this->createProduct($batch, $context, $row, $payload),
            };
        }

        $this->markCommitted($rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createPartner(
        string $kind,
        string $codeField,
        MigrationBatch $batch,
        CutoverCommitContext $context,
        MigrationStagingRow $row,
        array $payload,
    ): void {
        $taxId = preg_replace('/\D+/', '', (string) ($this->stringValue($payload['tax_id'] ?? null) ?? ''));
        $address = implode(', ', array_filter([
            $this->stringValue($payload['address'] ?? null),
            $this->stringValue($payload['city'] ?? null),
        ]));
        $phone = $this->stringValue($payload['phone'] ?? null);
        $creditLimit = $this->parseDecimal($payload['credit_limit'] ?? null);

        $this->partners->create($kind, $batch, $context, $this->requiredString($payload, $codeField, $row), [
            'name' => $this->requiredString($payload, 'name', $row),
            'branch_id' => (int) $this->branchOrDefault($payload, $context, $row)->id,
            'email' => $this->stringValue($payload['email'] ?? null),
            'phone' => $phone === null ? null : mb_substr($phone, 0, 20),
            'address' => $address === '' ? null : $address,
            'status' => $this->isActive($payload) ? 'active' : 'inactive',
            'npwp_16' => strlen((string) $taxId) === 16 ? $taxId : null,
            'credit_limit' => $creditLimit !== null && bccomp($creditLimit, '0', 2) >= 0
                ? $this->money($creditLimit)
                : '0.00',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createProduct(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        MigrationStagingRow $row,
        array $payload,
    ): void {
        $code = $this->requiredString($payload, 'product_code', $row);
        $hasBranch = $this->hasBranchReference($payload);
        $cost = $this->parseDecimal($payload['cost_price'] ?? null);
        $price = $this->parseDecimal($payload['selling_price'] ?? null);

        $product = Product::query()->create([
            'company_id' => $context->companyId,
            'code' => $code,
            'name' => $this->requiredString($payload, 'name', $row),
            'product_category_id' => $this->categoryId(
                $this->stringValue($payload['category_name'] ?? null),
                $batch,
                $context,
            ),
            'unit_id' => $this->unitId($this->stringValue($payload['unit_name'] ?? null), $batch, $context),
            'branch_id' => $hasBranch ? (int) $this->branchFor($payload, $context, $row)->id : null,
            'cost' => $cost !== null && bccomp($cost, '0', 2) >= 0 ? $this->money($cost) : '0.00',
            'selling_price' => $price !== null && bccomp($price, '0', 2) >= 0 ? $this->money($price) : '0.00',
            'tracking_mode' => Product::TRACKING_NONE,
            'status' => $this->isActive($payload) ? 'active' : 'inactive',
        ]);

        $this->recorder->record($batch, $product, $context->userId, metadata: [
            CutoverPartnerProvisioner::EXTERNAL_CODE_KEY => $code,
            'name' => $product->name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function hasBranchReference(array $payload): bool
    {
        return $this->stringValue($payload['branch_code'] ?? null) !== null
            || $this->stringValue($payload['branch_id'] ?? null) !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function branchOrDefault(array $payload, CutoverCommitContext $context, MigrationStagingRow $row): Branch
    {
        if ($this->hasBranchReference($payload)) {
            return $this->branchFor($payload, $context, $row);
        }

        $query = Branch::query()->orderBy('id');
        CompanyQueryScope::apply($query, $context->companyId);
        $first = $query->first();

        if ($first === null) {
            throw $this->invalidRow($row, 'dry_run.branch_required');
        }

        return $first;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isActive(array $payload): bool
    {
        $raw = $payload['is_active'] ?? null;

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return true;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    private function categoryId(?string $name, MigrationBatch $batch, CutoverCommitContext $context): int
    {
        $category = $name === null ? null : ProductCategory::query()->where('name', $name)->orderBy('id')->first();
        $category ??= ProductCategory::query()->orderBy('id')->first();

        if ($category === null) {
            $category = ProductCategory::query()->create(['name' => __('data_migration.commit.default_category')]);
            $this->recorder->record($batch, $category, $context->userId, metadata: ['name' => $category->name]);
        }

        return (int) $category->id;
    }

    private function unitId(?string $name, MigrationBatch $batch, CutoverCommitContext $context): int
    {
        $unit = $name === null ? null : Unit::query()->where('name', $name)->orderBy('id')->first();
        $unit ??= Unit::query()->orderBy('id')->first();

        if ($unit === null) {
            $label = __('data_migration.commit.default_unit');
            $unit = Unit::query()->create(['name' => $label, 'symbol' => Str::substr($label, 0, 8)]);
            $this->recorder->record($batch, $unit, $context->userId, metadata: ['name' => $unit->name]);
        }

        return (int) $unit->id;
    }
}
