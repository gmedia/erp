<?php

namespace App\Actions\SalesReturns;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\SalesReturn;
use Illuminate\Support\Carbon;

/**
 * Nomor retur penjualan `SR-YYYY-NNNNNN` (yearly, padding 6).
 *
 * Logika bersama ada di GenerateDefaultDocumentNumberAction. Migrasi tidak menanam baris
 * document_sequences; definisi dibuat on-demand.
 */
class GenerateSalesReturnNumberAction
{
    private const DOCUMENT_TYPE = 'sales_return';

    private const DEFAULT_PREFIX = 'SR';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(int $branchId, Carbon $date, ?int $companyId = null): string
    {
        return $this->numbers->execute(
            self::DOCUMENT_TYPE,
            self::DEFAULT_PREFIX,
            $branchId,
            $date,
            $companyId,
            SalesReturn::class,
            'return_number',
        );
    }
}
