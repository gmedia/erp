<?php

namespace App\Imports;

/**
 * Impor rutin data master milik satu perusahaan (#2045). Setiap baris valid menjadi record baru di perusahaan aktif.
 */
abstract class CompanyMasterImport extends MasterImport
{
    public function __construct(protected readonly int $companyId) {}
}
