<?php

namespace App\Actions\ProductPrices;

use App\Imports\ProductPriceImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ImportProductPricesAction
{
    /**
     * @return array{imported: int, skipped: int, errors: list<array{row: int, field: string, message: string}>}
     */
    public function execute(UploadedFile $file, int $companyId, ?int $writableBranchId): array
    {
        $importer = new ProductPriceImport($companyId, $writableBranchId);

        Excel::import($importer, $file);

        return $importer->summary();
    }
}
