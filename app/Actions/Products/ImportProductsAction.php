<?php

namespace App\Actions\Products;

use App\Imports\ProductImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ImportProductsAction
{
    /**
     * @return array{imported: int, skipped: int, errors: list<array{row: int, field: string, message: string}>}
     */
    public function execute(UploadedFile $file, int $companyId): array
    {
        $importer = new ProductImport($companyId);

        Excel::import($importer, $file);

        return $importer->summary();
    }
}
