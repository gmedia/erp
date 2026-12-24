<?php

namespace App\Imports;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Support\Company\CompanyQueryScope;

class ProductImport extends CompanyMasterImport
{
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

    protected function createRecord(array $row, array $lookups): void
    {
        Product::query()->create([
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
        ]);
    }
}
