<?php

namespace App\Actions\SalesOrders;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Models\DocumentSequence;
use Illuminate\Support\Carbon;

/**
 * Nomor pesanan penjualan `SO` (`{PREFIX}-{YYYY}-{SEQ}`, yearly, padding 6).
 *
 * Definisi default dibuat on-demand lewat EnsureDefaultDocumentSequenceAction (dipakai bersama
 * dengan penawaran). Migrasi tidak menanam baris `document_sequences`.
 */
class GenerateSalesOrderNumberAction
{
    private const DOCUMENT_TYPE = 'sales_order';

    private const DEFAULT_PREFIX = 'SO';

    private const DEFAULT_FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const DEFAULT_PADDING = 6;

    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly EnsureDefaultDocumentSequenceAction $defaults,
    ) {}

    public function execute(int $branchId, Carbon $date, ?int $companyId = null): string
    {
        $resolvedCompanyId = $this->defaults->execute(
            documentType: self::DOCUMENT_TYPE,
            companyId: $companyId ?? DocumentSequence::DEFAULT_COMPANY_ID,
            prefix: self::DEFAULT_PREFIX,
            formatPattern: self::DEFAULT_FORMAT_PATTERN,
            padding: self::DEFAULT_PADDING,
            branchId: $branchId,
        );

        return $this->numbers->execute(
            documentType: self::DOCUMENT_TYPE,
            branchId: $branchId,
            date: $date,
            companyId: $resolvedCompanyId,
        );
    }
}
