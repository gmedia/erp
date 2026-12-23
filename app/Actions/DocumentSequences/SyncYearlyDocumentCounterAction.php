<?php

namespace App\Actions\DocumentSequences;

use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Menyelaraskan counter `document_sequences` dengan nomor tertinggi yang SUDAH ADA pada tabel dokumen,
 * di semua perusahaan.
 *
 * Counter dan teks nomornya mengikuti definisi yang akan dipakai GenerateDocumentNumberAction, termasuk
 * awalan, format, reset, dan cabang yang diatur admin di layar Nomor Dokumen (#1943). Awalan dan format dari
 * pemanggil (bawaan `{PREFIX}-YYYY-*`, yearly) hanya dipakai bila definisi belum ada.
 *
 * Mencegah 1062 `*_number_unique` saat counter baru (last_number=0) menerbitkan nomor yang sudah
 * dipakai data seed/impor atau perusahaan lain. Tanpa sinkron ini, TransactionRetrier mengulang nomor
 * yang sama dan berakhir 409 `concurrency.conflict` permanen.
 *
 * Hanya menaikkan counter (tidak pernah menurunkannya) agar nomor yang sudah diterbitkan tidak mundur.
 * Panggil di dalam transaksi yang menyimpan dokumennya, agar kunci baris counter bertahan sampai selesai.
 */
class SyncYearlyDocumentCounterAction
{
    private const MYSQL_DUPLICATE_ENTRY = 1062;

    /**
     * @param  int|null  $companyId  Null bila `companies` kosong (definisi tersimpan dengan company_id NULL).
     * @param  class-string<Model>  $modelClass  Model pemilik kolom nomor dokumen (mis. CreditNote).
     * @param  int|null  $branchId  Cabang yang sama dengan yang dikirim ke GenerateDocumentNumberAction.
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
        ?int $branchId = null,
    ): void {
        // 1) Kunci baris definisi (ALL) lebih dulu, sesuai urutan GenerateDocumentNumberAction.
        $definition = $this->lockDefinition($companyId, $branchId, $documentType) ?? new DocumentSequence([
            'company_id' => $companyId,
            'document_type' => $documentType,
            'prefix' => $prefix,
            'format_pattern' => $formatPattern,
            'reset_policy' => 'yearly',
            'padding' => $padding,
        ]);

        // 2) Lalu baris counter periodenya: buat bila belum ada, tangkap 1062 bila kalah balapan, lalu kunci.
        $counter = $this->lockOrCreateCounter($definition, $definition->periodKeyFor($date));

        // 3) Tertinggi dihitung sekali, lalu naikkan counter bila tertinggal (tidak pernah menurunkan).
        $highestExisting = $this->highestExisting(
            $modelClass,
            $numberColumn,
            $definition->formatNumber('{SEQ}', $date, $branchId),
        );

        if ((int) $counter->last_number < $highestExisting) {
            $counter->forceFill(['last_number' => $highestExisting])->save();
        }
    }

    /**
     * Angka urut tertinggi di antara nomor yang teksnya sama dengan $format di luar `{SEQ}` (0 bila belum ada).
     *
     * @param  class-string<Model>  $modelClass
     * @param  string  $format  Teks nomor dengan `{SEQ}` di posisi angka urut, mis. `SO-2026-{SEQ}`.
     */
    public function highestExisting(string $modelClass, string $numberColumn, string $format): int
    {
        [$before, $after] = [...explode('{SEQ}', $format, 2), ''];
        // Escape wildcard LIKE agar prefiks yang memuat % atau _ tidak salah cocok.
        $pattern = addcslashes($before, '%_\\') . '%' . addcslashes($after, '%_\\');

        return (int) ($modelClass::query()
            ->where($numberColumn, 'like', $pattern)
            ->pluck($numberColumn)
            ->map(fn ($value): string => mb_substr((string) $value, mb_strlen($before), -mb_strlen($after) ?: null))
            // Hanya angka yang muat di integer: tahun dari format lama atau nomor manual yang terlalu panjang dilewati.
            ->filter(fn (string $sequence): bool => preg_match('/^\d{1,18}$/', $sequence) === 1)
            ->map(fn (string $sequence): int => (int) $sequence)
            ->max() ?? 0);
    }

    /**
     * Definisi aktif yang dipilih GenerateDocumentNumberAction: cabang spesifik diutamakan, lalu global.
     */
    private function lockDefinition(?int $companyId, ?int $branchId, string $documentType): ?DocumentSequence
    {
        $definitions = DocumentSequence::query()
            ->active()
            ->where('company_id', $companyId)
            ->where('document_type', $documentType)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->lockForUpdate();

        return ($branchId !== null ? $definitions->clone()->where('branch_id', $branchId)->first() : null)
            ?? $definitions->whereNull('branch_id')->first();
    }

    /**
     * Baris counter terkunci. Dibuat bila belum ada; kekalahan balapan (1062) dibaca ulang dengan kunci.
     */
    private function lockOrCreateCounter(DocumentSequence $definition, string $periodKey): DocumentSequence
    {
        $counter = $this->findCounter($definition, $periodKey);

        if ($counter !== null) {
            return $counter;
        }

        try {
            DocumentSequence::query()->create([
                ...$definition->only(['company_id', 'branch_id', 'document_type', 'prefix', 'format_pattern', 'reset_policy', 'padding']),
                'period_key' => $periodKey,
                'last_number' => 0,
                'is_active' => true,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== self::MYSQL_DUPLICATE_ENTRY) {
                throw $exception;
            }
        }

        $counter = $this->findCounter($definition, $periodKey);

        if ($counter === null) {
            throw new RuntimeException('Counter dokumen tidak ditemukan setelah dibuat.');
        }

        return $counter;
    }

    private function findCounter(DocumentSequence $definition, string $periodKey): ?DocumentSequence
    {
        return DocumentSequence::query()
            ->where('company_id', $definition->company_id)
            ->where('branch_id', $definition->branch_id)
            ->where('document_type', $definition->document_type)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();
    }
}
