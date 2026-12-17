<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Konflik stok fisik pada pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * Respons 409 membawa `error_code` stabil `wms.offline_stock_conflict` beserta `details`
 * (alias `conflict`) berisi kuantitas dan kandidat bin/lot alternatif berurutan FEFO/FIFO.
 */
class WmsOfflineStockConflictException extends ApiErrorException
{
    public const ERROR_CODE = 'wms.offline_stock_conflict';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message,
        public readonly array $details,
        public readonly bool $idempotentReplay = false,
    ) {
        parent::__construct(409, self::ERROR_CODE, $message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error_code' => $this->errorCode,
            'code' => $this->errorCode,
            'idempotent_replay' => $this->idempotentReplay,
            'details' => $this->details,
            'conflict' => $this->details,
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
