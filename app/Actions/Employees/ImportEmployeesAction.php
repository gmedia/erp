<?php

namespace App\Actions\Employees;

use App\Imports\EmployeeImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ImportEmployeesAction
{
    /**
     * Execute the import process.
     */
    public function execute(UploadedFile $file, ?int $companyId = null, bool $allCompanies = false, ?int $branchId = null): array
    {
        $importer = new EmployeeImport($companyId, $allCompanies, $branchId);

        // Import the file using the importer class
        Excel::import($importer, $file);

        // Return the summary
        return [
            'imported' => $importer->importedCount,
            'skipped' => $importer->skippedCount,
            'errors' => $importer->errors,
        ];
    }
}
