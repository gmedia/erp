<?php

namespace App\Imports;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Support\Company\CompanyQueryScope;

class CustomerImport extends CompanyMasterImport
{
    public static function columns(): array
    {
        return [
            'name' => self::TEXT,
            'email' => self::TEXT,
            'phone' => self::TEXT,
            'address' => self::TEXT,
            'branch' => self::TEXT,
            'category' => self::TEXT,
            'status' => self::OPTION,
            'credit_limit' => self::NUMBER,
            'payment_terms_days' => self::NUMBER,
            'notes' => self::TEXT,
        ];
    }

    protected function identityColumn(): string
    {
        return 'email';
    }

    protected function identityIsTaken(array $row, array $lookups): bool
    {
        $customers = Customer::query()->where('email', $row['email']);
        CompanyQueryScope::apply($customers, $this->companyId);

        return $customers->exists();
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['required', 'string', 'max:10000'],
            'branch' => ['required', 'string'],
            'category' => ['required', 'string'],
            'status' => ['required', $this->optionRule(['active', 'inactive'])],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:' . self::MAX_AMOUNT],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function lookups(): array
    {
        $maps = $this->preloadLookupMaps([
            'branches' => ['model' => Branch::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
            'categories' => ['model' => CustomerCategory::class],
        ]);

        return [
            $this->lookupConfig($maps['branches'], 'branch', __('import_rows.entity_branch'), 'branch_id'),
            $this->lookupConfig($maps['categories'], 'category', __('import_rows.entity_category'), 'category_id'),
        ];
    }

    protected function createRecord(array $row, array $lookups): void
    {
        Customer::query()->create([
            'company_id' => $this->companyId,
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'address' => $row['address'],
            'branch_id' => $lookups['branch_id'],
            'category_id' => $lookups['category_id'],
            'status' => $row['status'],
            'notes' => $row['notes'],
            // Sel kosong memakai default tabel.
            ...array_filter([
                'credit_limit' => $row['credit_limit'],
                'payment_terms_days' => $row['payment_terms_days'],
            ], filled(...)),
        ]);
    }
}
