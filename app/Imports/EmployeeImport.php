<?php

namespace App\Imports;

use App\Actions\Hr\SyncBasicSalaryComponentAction;
use App\Imports\Concerns\InteractsWithImportRows;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Position;
use App\Support\Company\CompanyQueryScope;
use App\Support\Company\EmployeeCompanyQueryScope;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use RuntimeException;

class EmployeeImport implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    use InteractsWithImportRows;

    public int $importedCount = 0;
    public int $skippedCount = 0; // Skipped due to duplicates (if we use skip mode) or other non-fatal reasons
    public array $errors = [];

    protected $departments;
    protected $positions;
    protected $branches;
    protected $companies;

    /**
     * Baris hanya boleh merujuk cabang, perusahaan, dan karyawan milik `$companyId` (perusahaan aktif), kecuali
     * `$allCompanies` (pemegang `view_all_companies`). `$companyId` null = tanpa batasan. `$branchId` terisi = baris
     * juga hanya boleh merujuk cabang itu dan karyawannya.
     */
    public function __construct(
        private readonly ?int $companyId = null,
        private readonly bool $allCompanies = false,
        private readonly ?int $branchId = null,
    ) {
        $lookupCompanyId = $allCompanies ? null : $companyId;

        [
            'departments' => $this->departments,
            'positions' => $this->positions,
            'branches' => $this->branches,
            'companies' => $this->companies,
        ] = $this->preloadLookupMaps([
            'departments' => ['model' => Department::class],
            'positions' => ['model' => Position::class],
            'branches' => [
                'model' => Branch::class,
                'scope' => function ($query) use ($lookupCompanyId): void {
                    CompanyQueryScope::apply($query, $lookupCompanyId);
                    $query->when($this->branchId, fn ($q, int $id) => $q->whereKey($id));
                },
            ],
            'companies' => [
                'model' => Company::class,
                'scope' => fn ($query) => $query->when($lookupCompanyId, fn ($q, int $id) => $q->whereKey($id)),
            ],
        ]);
    }

    public function collection(Collection $rows)
    {
        $this->processImportCollection(
            $rows,
            [
                'employee_id' => 'required|string',
                'name' => 'required|string|max:255',
                'email' => 'required|email', // We check uniqueness manually for upsert/skip logic
                'phone' => 'nullable|string|max:20',
                'department' => 'required|string',
                'position' => 'required|string',
                'branch' => 'required|string',
                'company' => 'nullable|string',
                'salary' => 'nullable|numeric|min:0',
                'hire_date' => 'required|date_format:Y-m-d',
                'employment_status' => 'required|string|in:regular,intern',
                'termination_date' => 'nullable|date_format:Y-m-d',
            ],
            [
                [
                    'lookup' => $this->departments,
                    'source' => 'department',
                    'entity' => 'Department',
                    'target' => 'department_id',
                ],
                [
                    'lookup' => $this->positions,
                    'source' => 'position',
                    'entity' => 'Position',
                    'target' => 'position_id',
                ],
                [
                    'lookup' => $this->branches,
                    'source' => 'branch',
                    'entity' => 'Branch',
                    'target' => 'branch_id',
                ],
                [
                    'lookup' => $this->companies,
                    'source' => 'company',
                    'entity' => 'Company',
                    'target' => 'company_id',
                    'required' => false,
                ],
            ],
            function (array $rowData, array $resolvedLookups): void {
                $this->assertEmployeeInScope($rowData);

                $companyId = $resolvedLookups['company_id'] ?? $this->companyId ?? $this->companies->first();
                $branchId = $this->allCompanies
                    ? $this->branchIdInCompany($rowData['branch'], (int) $companyId)
                    : $resolvedLookups['branch_id'];

                $employee = Employee::updateOrCreate(
                    ['email' => $rowData['email']],
                    [
                        'employee_id' => $rowData['employee_id'],
                        'name' => $rowData['name'],
                        'phone' => $rowData['phone'],
                    ]
                );

                // Mark any existing current employment as not current,
                // then create/update the new current employment
                Employment::where('employee_id', $employee->id)
                    ->where('is_current', true)
                    ->update(['is_current' => false]);

                $employment = Employment::updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'department_id' => $resolvedLookups['department_id'],
                        'position_id' => $resolvedLookups['position_id'],
                        'branch_id' => $branchId,
                    ],
                    [
                        'company_id' => $companyId,
                        'salary' => $rowData['salary'] ?? null,
                        'hire_date' => $rowData['hire_date'],
                        'employment_status' => $rowData['employment_status'],
                        'termination_date' => $rowData['termination_date'] ?? null,
                        'is_current' => true,
                    ]
                );

                app(SyncBasicSalaryComponentAction::class)->execute($employment);
            },
            false,
            false,
            fn (array $rowData): array => ['email', $rowData['email']]
        );
    }

    /**
     * Email dan NIK unik di semua perusahaan, jadi baris impor bisa menimpa karyawan perusahaan atau cabang lain.
     *
     * @param  array<string, mixed>  $rowData
     */
    private function assertEmployeeInScope(array $rowData): void
    {
        if ($this->allCompanies || $this->companyId === null) {
            return;
        }

        foreach (['email', 'employee_id'] as $key) {
            $own = Employee::query()->where($key, $rowData[$key]);
            EmployeeCompanyQueryScope::apply($own, $this->companyId, $this->branchId);

            if (! $own->exists() && Employee::query()->where($key, $rowData[$key])->exists()) {
                throw new RuntimeException($key . " '" . $rowData[$key] . "' is already in use.");
            }
        }
    }

    /**
     * Nama cabang bisa sama di beberapa perusahaan, jadi dicari di perusahaan penempatan.
     */
    private function branchIdInCompany(string $name, int $companyId): int
    {
        $branches = Branch::query()->where('name', $name);
        CompanyQueryScope::apply($branches, $companyId);

        return (int) ($branches->value('id') ?? throw new RuntimeException("Branch '" . $name . "' not found."));
    }
}
