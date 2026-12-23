<?php

namespace App\Actions\SalesOrders;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\SalesOrder;
use Illuminate\Support\Carbon;

/**
 * Nomor pesanan penjualan `SO` (`{PREFIX}-{YYYY}-{SEQ}`, yearly, padding 6).
 *
 * Logika bersama ada di GenerateDefaultDocumentNumberAction (dipakai juga oleh surat jalan).
 */
class GenerateSalesOrderNumberAction
{
    private const DOCUMENT_TYPE = 'sales_order';

    private const DEFAULT_PREFIX = 'SO';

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
            SalesOrder::class,
            'order_number',
        );
    }
}
