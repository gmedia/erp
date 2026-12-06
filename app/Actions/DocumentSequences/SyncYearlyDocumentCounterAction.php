<?php

namespace App\Actions\DocumentSequences;

use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use RuntimeException;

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
    private const MYSQL_DUPLICATE_ENTRY = 1062;

    /**
     * @param  int|null  $companyId  Null bila `companies` kosong (definisi tersimpan dengan company_id NULL).
     * @param  class-string<Model>  $modelClass  Model pemilik kolom nomor dokumen (mis. CreditNote).
     */
    public function execute(
        ?int $companyId,
        string $documentType,
        string $prefix,
        string $formatPattern,
        int $padding,
        Carbon $date,
        string $modelClass,
        string $numberColumn,
    ): void {
        $periodKey = $date->format('Y');

        // 1) Kunci baris definisi (ALL) lebih dulu, sesuai urutan GenerateDocumentNumberAction.
        $definition = $this->lockDefinition($companyId, $documentType);

        // 2) Lalu baris YYYY: buat bila belum ada, tangkap 1062 bila kalah balapan, lalu kunci.
        $counter = $this->lockOrCreateYearCounter(
            $companyId,
            $documentType,
            $prefix,
            $formatPattern,
            $padding,
            $periodKey,
            $definition instanceof DocumentSequence ? $definition->reset_policy : 'yearly',
        );

        // 3) Tertinggi dihitung sekali, lalu naikkan counter bila tertinggal (tidak pernah menurunkan).
        $highestExisting = $this->highestExisting($modelClass, $numberColumn, $prefix, $periodKey);

        if ((int) $counter->last_number < $highestExisting) {
            $counter->forceFill(['last_number' => $highestExisting])->save();
        }
    }

    /**
     * Angka urut tertinggi `{PREFIX}-YYYY-*` pada tahun tersebut (0 bila belum ada).
     *
     * @param  class-string<Model>  $modelClass
     */
    public function highestExisting(string $modelClass, string $numberColumn, string $prefix, string $periodKey): int
    {
        $yearPrefix = $prefix . '-' . $periodKey . '-';
        // Escape wildcard LIKE agar prefiks yang memuat % atau _ tidak salah cocok.
        $pattern = addcslashes($yearPrefix, '%_\\') . '%';

        return (int) ($modelClass::query()
            ->where($numberColumn, 'like', $pattern)
            ->pluck($numberColumn)
            ->map(fn ($value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0);
    }

    private function lockDefinition(?int $companyId, string $documentType): ?DocumentSequence
    {
        return DocumentSequence::query()
            ->where('company_id', $companyId)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Baris counter YYYY terkunci. Dibuat bila belum ada; kekalahan balapan (1062) dibaca ulang dengan kunci.
     */
    private function lockOrCreateYearCounter(
        ?int $companyId,
        string $documentType,
        string $prefix,
        string $formatPattern,
        int $padding,
        string $periodKey,
        string $resetPolicy,
    ): DocumentSequence {
        $counter = $this->findYearCounter($companyId, $documentType, $periodKey);

        if ($counter !== null) {
            return $counter;
        }

        try {
            DocumentSequence::query()->create([
                'company_id' => $companyId,
                'branch_id' => null,
                'document_type' => $documentType,
                'period_key' => $periodKey,
                'prefix' => $prefix,
                'format_pattern' => $formatPattern,
                'reset_policy' => $resetPolicy,
                'padding' => $padding,
                'last_number' => 0,
                'is_active' => true,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== self::MYSQL_DUPLICATE_ENTRY) {
                throw $exception;
            }
        }

        $counter = $this->findYearCounter($companyId, $documentType, $periodKey);

        if ($counter === null) {
            throw new RuntimeException('Counter tahunan dokumen tidak ditemukan setelah dibuat.');
        }

        return $counter;
    }

    private function findYearCounter(?int $companyId, string $documentType, string $periodKey): ?DocumentSequence
    {
        return DocumentSequence::query()
            ->where('company_id', $companyId)
            ->whereNull('branch_id')
            ->where('document_type', $documentType)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();
    }
}
