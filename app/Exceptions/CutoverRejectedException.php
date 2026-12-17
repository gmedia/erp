<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Penolakan 422 operasi commit/rollback cutover (T7A-PR4, #1600) yang membawa rincian alasan
 * (mis. alasan blokir gerbang 39900, dokumen dengan aktivitas hilir) di kunci `data`.
 *
 * Respons: {"message": "...", "error_code": "data_migration.<alasan>", "data": {...}}.
 */
class CutoverRejectedException extends ApiErrorException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(string $errorCode, string $message, public readonly array $details = [])
    {
        parent::__construct(422, $errorCode, $message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error_code' => $this->errorCode,
            'data' => $this->details,
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
