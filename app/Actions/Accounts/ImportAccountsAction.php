<?php

namespace App\Actions\Accounts;

use App\Imports\AccountImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ImportAccountsAction
{
    /**
     * @return array{imported: int, skipped: int, errors: list<array{row: int, field: string, message: string}>}
     */
    public function execute(UploadedFile $file, int $coaVersionId): array
    {
        $importer = new AccountImport($coaVersionId);

        Excel::import($importer, $file);

        return $importer->summary();
    }
}
