<?php

namespace App\Actions\Projects;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Models\DocumentSequence;
use App\Models\Project;
use Illuminate\Support\Carbon;

/**
 * Nomor proyek `PRJ-YYYY-NNNN` (yearly, padding 4) dari DocumentSequence (T4C-PR1, #1073).
 *
 * Definisi dibuat on-demand dan counter tahunan disinkronkan dengan nomor proyek yang sudah ada,
 * sehingga data seed/impor tidak menyebabkan bentrok `project_number` unik.
 */
class GenerateProjectNumberAction
{
    private const FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const PADDING = 4;

    public function __construct(
        private readonly EnsureDefaultDocumentSequenceAction $defaults,
        private readonly SyncYearlyDocumentCounterAction $syncCounter,
        private readonly GenerateDocumentNumberAction $numbers,
    ) {}

    public function execute(?int $branchId, Carbon $date, ?int $companyId = null): string
    {
        $resolvedCompanyId = $this->defaults->execute(
            documentType: Project::DOCUMENT_TYPE,
            companyId: $companyId ?? DocumentSequence::DEFAULT_COMPANY_ID,
            prefix: Project::DOCUMENT_PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            branchId: $branchId,
        );

        $this->syncCounter->execute(
            companyId: $resolvedCompanyId,
            documentType: Project::DOCUMENT_TYPE,
            prefix: Project::DOCUMENT_PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            date: $date,
            modelClass: Project::class,
            numberColumn: 'project_number',
        );

        return $this->numbers->execute(
            documentType: Project::DOCUMENT_TYPE,
            branchId: $branchId,
            date: $date,
            companyId: $resolvedCompanyId,
        );
    }
}
