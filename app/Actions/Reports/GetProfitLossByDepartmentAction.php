<?php

namespace App\Actions\Reports;

use App\Http\Requests\Reports\ProfitLossByDepartmentReportRequest;
use App\Services\FinancialReportService;

class GetProfitLossByDepartmentAction
{
    public function __construct(
        private readonly FinancialReportService $reportService,
    ) {}

    /**
     * Laba Rugi per departemen untuk tahun fiskal terpilih (dan cabang opsional).
     * Tidak ada filter departemen maupun perbandingan: pivot selalu menampilkan semua
     * departemen yang punya mutasi, ditambah kolom tanpa departemen dan total.
     */
    public function execute(ProfitLossByDepartmentReportRequest $request, ?int $companyId = null): array
    {
        return $this->reportService->getProfitLossByDepartment(
            (int) $request->integer('fiscal_year_id'),
            $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
            $companyId,
        );
    }
}
