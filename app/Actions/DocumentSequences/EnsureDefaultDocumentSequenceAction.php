<?php

namespace App\Actions\DocumentSequences;

use App\Models\Company;
use App\Models\DocumentSequence;
use Illuminate\Database\QueryException;

/**
 * Memastikan ada definisi nomor default (global, `period_key = ALL`) untuk satu jenis dokumen.
 *
 * Definisi yang sudah dikonfigurasi admin (spesifik cabang maupun global) tidak pernah ditimpa.
 * Bila belum ada, dibuat default sesuai parameter. Pembuatan idempoten: pembuat kedua yang kalah
 * balapan menerima 1062 dan cukup membaca baris yang sudah dibuat pesaingnya.
 *
 * Migrasi TIDAK menanam definisi ini; ia dibuat saat dibutuhkan agar tidak terikat pada `companies`.
 */
class EnsureDefaultDocumentSequenceAction
{
    private const MYSQL_DUPLICATE_ENTRY = 1062;

    public function execute(
        string $documentType,
        int $companyId,
        string $prefix,
        string $formatPattern,
        int $padding,
        string $resetPolicy = 'yearly',
    ): void {
        // Kunci pencarian harus sama dengan kunci penyimpanan dan kunci resolve di GenerateDocumentNumberAction.
        $resolvedCompanyId = Company::query()->whereKey($companyId)->exists() ? $companyId : null;

        $exists = DocumentSequence::query()
            ->active()
            ->where('company_id', $resolvedCompanyId)
            ->where('document_type', $documentType)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->exists();

        if ($exists) {
            return;
        }

        try {
            DocumentSequence::query()->create([
                'company_id' => $resolvedCompanyId,
                'branch_id' => null,
                'document_type' => $documentType,
                'prefix' => $prefix,
                'format_pattern' => $formatPattern,
                'period_key' => DocumentSequence::PERIOD_ALL,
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
    }
}
