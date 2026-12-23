<?php

namespace App\Actions\DocumentSequences;

use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Nomor dokumen O2C default `{PREFIX}-{YYYY}-{SEQ}` (yearly, padding 6), dipakai bersama oleh
 * SO dan surat jalan agar tidak ada logika ganda (SonarCloud duplication, PR #982).
 *
 * Definisi default dibuat on-demand lewat EnsureDefaultDocumentSequenceAction. Migrasi tidak
 * menanam baris `document_sequences`.
 */
class GenerateDefaultDocumentNumberAction
{
    private const DEFAULT_FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const DEFAULT_PADDING = 6;

    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly EnsureDefaultDocumentSequenceAction $defaults,
        private readonly SyncYearlyDocumentCounterAction $syncCounter,
    ) {}

    /**
     * @param  class-string<Model>|null  $existingModel  Model pemilik nomor yang sudah terbit (mis. CreditNote).
     *                                                   Bila diisi, counter tahunan disinkronkan dulu agar
     *                                                   tidak menerbitkan nomor yang sudah ada (1062 -> 409).
     */
    public function execute(
        string $documentType,
        string $prefix,
        ?int $branchId,
        Carbon $date,
        ?int $companyId = null,
        ?string $existingModel = null,
        string $numberColumn = 'number',
    ): string {
        $resolvedCompanyId = $this->defaults->execute(
            documentType: $documentType,
            companyId: $companyId ?? DocumentSequence::DEFAULT_COMPANY_ID,
            prefix: $prefix,
            formatPattern: self::DEFAULT_FORMAT_PATTERN,
            padding: self::DEFAULT_PADDING,
            branchId: $branchId,
        );

        if ($existingModel !== null) {
            $this->syncCounter->execute(
                companyId: $resolvedCompanyId,
                documentType: $documentType,
                prefix: $prefix,
                formatPattern: self::DEFAULT_FORMAT_PATTERN,
                padding: self::DEFAULT_PADDING,
                date: $date,
                modelClass: $existingModel,
                numberColumn: $numberColumn,
                branchId: $branchId,
            );
        }

        return $this->numbers->execute(
            documentType: $documentType,
            branchId: $branchId,
            date: $date,
            companyId: $resolvedCompanyId,
        );
    }
}
