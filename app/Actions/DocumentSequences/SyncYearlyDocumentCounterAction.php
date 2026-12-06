<?php

namespace App\Actions\DocumentSequences;

use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Menyelaraskan counter tahunan `document_sequences` (period_key=YYYY, branch NULL) dengan nomor
 * `{PREFIX}-YYYY-*` tertinggi yang SUDAH ADA pada tabel dokumen.
 *
 * Mencegah 1062 `*_number_unique` saat counter baru (last_number=0) menerbitkan nomor yang sudah
 * dipakai data seed/impor. Tanpa sinkron ini, TransactionRetrier mengulang nomor yang sama dan
 * berakhir 409 `concurrency.conflict` permanen.
 *
 * Hanya menaikkan counter (tidak pernah menurunkannya) agar nomor yang sudah diterbitkan tidak mundur.
 */
class SyncYearlyDocumentCounterAction
{
    /**
     * @param  class-string<Model>  $modelClass  Model pemilik kolom nomor dokumen (mis. CreditNote).
     */
    public function execute(
        int $companyId,
        string $documentType,
        string $prefix,
        string $formatPattern,
        int $padding,
        Carbon $date,
        string $modelClass,
        string $numberColumn,
    ): void {
        $periodKey = $date->format('Y');
        $highestExisting = $this->highestExisting($modelClass, $numberColumn, $prefix, $periodKey);

        DocumentSequence::query()->firstOrCreate(
            [
                'company_id' => $companyId,
                'branch_id' => null,
                'document_type' => $documentType,
                'period_key' => $periodKey,
            ],
            [
                'prefix' => $prefix,
                'format_pattern' => $formatPattern,
                'reset_policy' => 'yearly',
                'padding' => $padding,
                'last_number' => $highestExisting,
                'is_active' => true,
            ],
        );

        DocumentSequence::query()
            ->where('company_id', $companyId)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->where('period_key', $periodKey)
            ->where('last_number', '<', $highestExisting)
            ->update(['last_number' => $highestExisting]);
    }

    /**
     * Angka urut tertinggi `{PREFIX}-YYYY-*` pada tahun tersebut (0 bila belum ada).
     *
     * @param  class-string<Model>  $modelClass
     */
    public function highestExisting(string $modelClass, string $numberColumn, string $prefix, string $periodKey): int
    {
        $yearPrefix = $prefix . '-' . $periodKey . '-';

        return (int) ($modelClass::query()
            ->where($numberColumn, 'like', $yearPrefix . '%')
            ->pluck($numberColumn)
            ->map(fn ($value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0);
    }
}
