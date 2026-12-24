<?php

namespace App\Imports;

use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Imports\Concerns\InteractsWithImportRows;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\AssetModel;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Supplier;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\SpreadsheetDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class AssetImport implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    use HasSupportedCurrencyRules;
    use InteractsWithImportRows;

    private const DATE_COLUMNS = ['purchase_date', 'warranty_end_date', 'depreciation_start_date'];

    public int $importedCount = 0;
    public int $skippedCount = 0;
    public array $errors = [];

    protected $categories;
    protected $models;
    protected $branches;
    protected $locations;
    protected $departments;
    protected $employees;
    protected $suppliers;
    protected $accounts;

    public function __construct(private readonly int $companyId)
    {
        ['categories' => $this->categories,
            'models' => $this->models,
            'branches' => $this->branches,
            'locations' => $this->locations,
            'departments' => $this->departments,
            'employees' => $this->employees,
            'suppliers' => $this->suppliers,
            'accounts' => $this->accounts] = $this->preloadLookupMaps([
                'categories' => ['model' => AssetCategory::class],
                'models' => ['model' => AssetModel::class, 'key' => 'model_name'],
                'branches' => ['model' => Branch::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
                'locations' => ['model' => AssetLocation::class, 'scope' => fn ($query) => $query->forCompany($this->companyId)],
                'departments' => ['model' => Department::class],
                'employees' => ['model' => Employee::class, 'scope' => fn ($query) => $this->scopeEmployees($query)],
                'suppliers' => ['model' => Supplier::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
                'accounts' => ['model' => Account::class, 'key' => 'code', 'scope' => fn ($query) => $this->scopeAccounts($query)],
            ]);
    }

    public function collection(Collection $rows)
    {
        $this->processImportCollection(
            $rows->map($this->normalizeDateCells(...)),
            [
                'asset_code' => 'required|string|max:255',
                'name' => 'required|string|max:255',
                'asset_category' => 'nullable|string',
                'asset_model' => 'nullable|string',
                'branch' => 'nullable|string',
                'location' => 'nullable|string',
                'department' => 'nullable|string',
                'employee' => 'nullable|string',
                'supplier' => 'nullable|string',
                'serial_number' => 'nullable|string|max:255',
                'barcode' => 'nullable|string|max:255',
                'purchase_date' => ['required', SpreadsheetDate::rule()],
                'purchase_cost' => 'required|numeric',
                'currency' => ['required', ...$this->supportedCurrencyRules()],
                'warranty_end_date' => ['nullable', SpreadsheetDate::rule()],
                'status' => 'required|in:draft,active,maintenance,disposed,lost',
                'condition' => 'nullable|in:good,needs_repair,damaged',
                'notes' => 'nullable|string',
                'depreciation_method' => 'nullable|in:straight_line,declining_balance',
                'depreciation_start_date' => ['nullable', SpreadsheetDate::rule()],
                'useful_life_months' => 'nullable|integer|min:0',
                'salvage_value' => 'nullable|numeric|min:0',
            ],
            [
                $this->lookupConfig($this->categories, 'asset_category', 'Category', 'category_id'),
                $this->lookupConfig($this->models, 'asset_model', 'Model', 'model_id'),
                $this->lookupConfig($this->branches, 'branch', 'Branch', 'branch_id'),
                $this->lookupConfig($this->locations, 'location', 'Location', 'location_id'),
                $this->lookupConfig($this->departments, 'department', 'Department', 'department_id'),
                $this->lookupConfig($this->employees, 'employee', 'Employee', 'employee_id'),
                $this->lookupConfig($this->suppliers, 'supplier', 'Supplier', 'supplier_id'),
                $this->lookupConfig($this->accounts, 'depreciation_expense_account', 'Account', 'depreciation_expense_account_id'),
                $this->lookupConfig($this->accounts, 'accumulated_depr_account', 'Account', 'accumulated_depr_account_id'),
            ],
            function (array $rowData, array $resolvedLookups): void {
                // Kode aset bisa sama di beberapa perusahaan: hanya aset perusahaan ini yang boleh ditimpa.
                $assets = Asset::query();
                CompanyQueryScope::apply($assets, $this->companyId);

                $assets->updateOrCreate(
                    ['asset_code' => $rowData['asset_code']],
                    [
                        'company_id' => $this->companyId,
                        'name' => $rowData['name'],
                        'asset_category_id' => $resolvedLookups['category_id'],
                        'asset_model_id' => $resolvedLookups['model_id'],
                        'branch_id' => $resolvedLookups['branch_id'],
                        'asset_location_id' => $resolvedLookups['location_id'],
                        'department_id' => $resolvedLookups['department_id'],
                        'employee_id' => $resolvedLookups['employee_id'],
                        'supplier_id' => $resolvedLookups['supplier_id'],
                        'serial_number' => $rowData['serial_number'] ?? null,
                        'barcode' => $rowData['barcode'] ?? null,
                        'purchase_date' => $rowData['purchase_date'],
                        'purchase_cost' => is_array($rowData['purchase_cost'])
                            ? reset($rowData['purchase_cost'])
                            : $rowData['purchase_cost'],
                        'currency' => strtoupper($rowData['currency']),
                        'warranty_end_date' => $rowData['warranty_end_date'] ?? null,
                        'status' => strtolower($rowData['status']),
                        'condition' => isset($rowData['condition']) ? strtolower($rowData['condition']) : null,
                        'notes' => $rowData['notes'] ?? null,
                        ...$this->depreciationAttributes($rowData, $resolvedLookups),
                    ]
                );
            },
            true,
            true,
            fn (array $rowData): array => ['asset_code', $rowData['asset_code']]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeDateCells(mixed $row): array
    {
        $rowData = $this->rowToArray($row);

        foreach (self::DATE_COLUMNS as $column) {
            if (isset($rowData[$column])) {
                $rowData[$column] = SpreadsheetDate::normalize($rowData[$column]);
            }
        }

        return $rowData;
    }

    /**
     * Kolom penyusutan bersifat opsional. Kolom yang tidak ada di berkas atau selnya kosong tidak ikut ditulis: aset lama
     * mempertahankan nilainya, aset baru memakai default tabel.
     *
     * @param  array<string, mixed>  $rowData
     * @param  array<string, mixed>  $resolvedLookups
     * @return array<string, mixed>
     */
    private function depreciationAttributes(array $rowData, array $resolvedLookups): array
    {
        return array_filter([
            'depreciation_method' => $rowData['depreciation_method'] ?? null,
            'depreciation_start_date' => $rowData['depreciation_start_date'] ?? null,
            'useful_life_months' => $rowData['useful_life_months'] ?? null,
            'salvage_value' => $rowData['salvage_value'] ?? null,
            'depreciation_expense_account_id' => $resolvedLookups['depreciation_expense_account_id'],
            'accumulated_depr_account_id' => $resolvedLookups['accumulated_depr_account_id'],
        ], filled(...));
    }

    /**
     * Kode akun hanya unik per versi COA. Pilihannya sama dengan form aset: akun daun aktif di COA aktif.
     *
     * @param  Builder<Account>  $query
     */
    private function scopeAccounts($query): void
    {
        $query->where('coa_version_id', CoaVersion::query()->where('status', 'active')->value('id') ?? 0)
            ->where('is_active', true)
            ->whereDoesntHave('children');
    }

    /**
     * Karyawan tidak punya `company_id`; perusahaannya mengikuti penempatan (employments). Karyawan yang berpenempatan
     * hanya di perusahaan lain tidak dapat dirujuk.
     *
     * @param  Builder<Employee>  $query
     */
    private function scopeEmployees($query): void
    {
        // Karyawan belum berpenempatan (belum terikat perusahaan mana pun) tetap dapat dirujuk.
        $query->where(fn ($inner) => $inner
            ->whereHas('employments', fn ($employment) => $employment->where('company_id', $this->companyId))
            ->orDoesntHave('employments'));
    }

    /**
     * Build a lookup config row for performImportFromRows.
     *
     * @return array<string, mixed>
     */
    private function lookupConfig($lookup, string $source, string $entity, string $target): array
    {
        return [
            'lookup' => $lookup,
            'source' => $source,
            'entity' => $entity,
            'target' => $target,
            'required' => false,
            'incrementSkippedOnFailure' => true,
        ];
    }
}
