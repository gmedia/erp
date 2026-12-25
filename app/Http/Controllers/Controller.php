<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

abstract class Controller
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    /**
     * Hapus model di dalam transaksi. Bila kode error in-use diisi, FK RESTRICT (errno 1451)
     * dijawab 422 alih-alih 500. QueryException lain (1062 duplicate, 1048 NOT NULL, dll.)
     * selalu dilempar ulang agar tidak salah dilabeli sebagai entitas sedang dipakai.
     */
    protected function destroyModel(Model $model, ?string $inUseErrorCode = null, ?string $inUseTranslationKey = null): JsonResponse
    {
        try {
            DB::transaction(function () use ($model): void {
                $model->delete();
            });
        } catch (QueryException $exception) {
            if ($inUseErrorCode !== null && $inUseTranslationKey !== null && $this->isForeignKeyViolation($exception)) {
                throw ApiErrorException::translated(422, $inUseErrorCode, $inUseTranslationKey);
            }

            throw $exception;
        }

        return response()->json(null, 204);
    }

    protected function isForeignKeyViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1451;
    }
}
