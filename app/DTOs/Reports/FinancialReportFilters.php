<?php

declare(strict_types=1);

namespace App\DTOs\Reports;

/**
 * Filter satu laporan keuangan. `companyId` dan `branchId` sudah diperiksa pemanggil.
 */
final readonly class FinancialReportFilters
{
    /**
     * @param  list<string>|null  $departmentKeys
     */
    public function __construct(
        public int $fiscalYearId,
        public int $companyId,
        public ?int $comparisonYearId = null,
        public ?int $branchId = null,
        public ?int $departmentId = null,
        public bool $withoutDepartment = false,
        public ?array $departmentKeys = null,
    ) {}
}
