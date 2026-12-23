<?php

namespace App\Actions\DeliveryOrders;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\DeliveryOrder;
use Illuminate\Support\Carbon;

/**
 * Nomor surat jalan `DO` (`{PREFIX}-{YYYY}-{SEQ}`, yearly, padding 6).
 *
 * Logika bersama ada di GenerateDefaultDocumentNumberAction (dipakai juga oleh SO).
 */
class GenerateDeliveryOrderNumberAction
{
    private const DOCUMENT_TYPE = 'delivery_order';

    private const DEFAULT_PREFIX = 'DO';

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
            DeliveryOrder::class,
            'delivery_number',
        );
    }
}
