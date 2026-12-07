<?php

namespace App\Actions\Hr;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\PayrollRun;
use Illuminate\Support\Carbon;

/**
 * Nomor payroll run `PAY` (`PAY-{YYYY}-{SEQ}`, yearly, padding 6).
 */
class GeneratePayrollRunNumberAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(int $branchId, ?int $companyId = null): string
    {
        return $this->numbers->execute(
            PayrollRun::DOCUMENT_TYPE,
            PayrollRun::DOCUMENT_PREFIX,
            $branchId,
            Carbon::now(),
            $companyId,
            PayrollRun::class,
            'document_number',
        );
    }
}
