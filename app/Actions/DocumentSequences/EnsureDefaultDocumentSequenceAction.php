<?php

namespace App\Actions\DocumentSequences;

use App\Domain\Company\CompanyScopeResolver;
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

    /**
     * @return int|null `company_id` yang benar-benar dipakai untuk definisi (null bila `companies` kosong).
     *                  Pemanggil WAJIB meneruskan nilai ini ke GenerateDocumentNumberAction agar kunci cocok.
     */
    public function execute(
        string $documentType,
        int $companyId,
        string $prefix,
        string $formatPattern,
        int $padding,
        string $resetPolicy = 'yearly',
        ?int $branchId = null,
        int $startingNumber = 0,
    ): ?int {
        // Kunci pencarian harus sama dengan kunci penyimpanan dan kunci resolve di GenerateDocumentNumberAction.
        $resolvedCompanyId = Company::query()->whereKey($companyId)->exists()
            ? $companyId
            : $this->fallbackCompanyId($companyId);

        // Definisi cabang A tidak boleh menghalangi pembuatan fallback global untuk cabang B.
        $exists = DocumentSequence::query()
            ->active()
            ->where('company_id', $resolvedCompanyId)
            ->where('document_type', $documentType)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->where(function ($query) use ($branchId): void {
                $query->whereNull('branch_id');

                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->exists();

        if ($exists) {
            return $resolvedCompanyId;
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
                'last_number' => max(0, $startingNumber),
                'is_active' => true,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== self::MYSQL_DUPLICATE_ENTRY) {
                throw $exception;
            }
        }

        return $resolvedCompanyId;
    }

    /**
     * `DEFAULT_COMPANY_ID` (placeholder) yang tidak ada di DB dipetakan ke perusahaan default
     * (`is_default` lalu id terkecil), bukan ke NULL, agar definisi nomor tetap terikat satu perusahaan.
     * Id eksplisit selain placeholder yang tidak ada tetap NULL (perilaku lama).
     */
    private function fallbackCompanyId(int $companyId): ?int
    {
        if ($companyId !== DocumentSequence::DEFAULT_COMPANY_ID) {
            return null;
        }

        return app(CompanyScopeResolver::class)->defaultCompanyId();
    }
}
