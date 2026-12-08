<?php

namespace App\Imports;

use App\Imports\Concerns\InteractsWithImportRows;
use App\Models\Branch;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class SupplierImport implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    use InteractsWithImportRows;

    public int $importedCount = 0;
    public int $skippedCount = 0;
    public array $errors = [];

    protected $categories;
    protected $branches;

    public function __construct(private readonly ?int $companyId = null)
    {
        ['categories' => $this->categories,
            'branches' => $this->branches] = $this->preloadLookupMaps([
                'categories' => ['model' => SupplierCategory::class],
                'branches' => ['model' => Branch::class, 'scope' => fn ($query) => CompanyQueryScope::apply($query, $this->companyId)],
            ]);
    }

    public function collection(Collection $rows)
    {
        $this->processImportCollection(
            $rows,
            [
                'name' => 'required|string|max:255',
                'email' => 'nullable|email',
                'phone' => 'nullable|string|max:20',
                'address' => 'nullable|string',
                'branch' => 'nullable|string',
                'category' => 'required|string',
                'status' => 'required|in:active,inactive',
            ],
            [
                [
                    'lookup' => $this->categories,
                    'source' => 'category',
                    'entity' => 'Category',
                    'target' => 'category_id',
                ],
                [
                    'lookup' => $this->branches,
                    'source' => 'branch',
                    'entity' => 'Branch',
                    'target' => 'branch_id',
                    'required' => false,
                ],
            ],
            function (array $rowData, array $resolvedLookups): void {
                $match = $this->matchAttributes($rowData);

                if (isset($match['email'])) {
                    // Kunci unik `email` global: pemasok milik perusahaan lain tidak pernah ditimpa.
                    $this->assertExistingInCompany(
                        Supplier::query()->where($match)->first(['id', 'company_id']),
                        $this->companyId,
                        'email',
                        (string) $match['email'],
                    );
                } elseif ($this->companyId !== null) {
                    // Nama tidak unik global: pencocokan hanya di dalam perusahaan aktif.
                    $match['company_id'] = $this->companyId;
                }

                Supplier::updateOrCreate(
                    $match,
                    [
                        ...($this->companyId !== null ? ['company_id' => $this->companyId] : []),
                        'name' => $rowData['name'],
                        'email' => $rowData['email'] ?? null,
                        'phone' => $rowData['phone'] ?? null,
                        'address' => $rowData['address'] ?? null,
                        'category_id' => $resolvedLookups['category_id'],
                        'branch_id' => $resolvedLookups['branch_id'],
                        'status' => $rowData['status'],
                    ]
                );
            },
            false,
            false,
            function (array $rowData): array {
                $match = $this->matchAttributes($rowData);
                $field = array_key_first($match);

                return [$field, $match[$field]];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $rowData
     * @return array<string, mixed>
     */
    private function matchAttributes(array $rowData): array
    {
        if (! empty($rowData['email'])) {
            return ['email' => $rowData['email']];
        }

        return ['name' => $rowData['name']];
    }
}
