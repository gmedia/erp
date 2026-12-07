<?php

namespace App\Actions\Hr;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Nomor pengajuan lembur `HR-OT` (`HR-OT-{YYYY}-{SEQ}`, yearly, padding 6).
 */
class GenerateOvertimeRequestNumberAction
{
    private const DOCUMENT_TYPE = 'overtime_request';

    private const PREFIX = 'HR-OT';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(int $branchId, CarbonImmutable $date, ?int $companyId = null): string
    {
        return $this->numbers->execute(
            self::DOCUMENT_TYPE,
            self::PREFIX,
            $branchId,
            Carbon::instance($date),
            $companyId,
        );
    }
}
