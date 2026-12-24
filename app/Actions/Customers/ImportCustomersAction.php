<?php

namespace App\Actions\Customers;

use App\Imports\CustomerImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ImportCustomersAction
{
    /**
     * @return array{imported: int, skipped: int, errors: list<array{row: int, field: string, message: string}>}
     */
    public function execute(UploadedFile $file, int $companyId): array
    {
        $importer = new CustomerImport($companyId);

        Excel::import($importer, $file);

        return $importer->summary();
    }
}
