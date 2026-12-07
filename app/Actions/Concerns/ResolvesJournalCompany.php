<?php

namespace App\Actions\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\JournalEntry;
use Illuminate\Validation\ValidationException;

/**
 * Guard same-company untuk jurnal (T4D-PR2, #1077).
 *
 * Seluruh cabang dalam satu jurnal (header + baris) harus milik satu perusahaan. Lintas
 * perusahaan wajib lewat jalur intercompany terpisah. Cabang tanpa `company_id` dianggap milik
 * perusahaan default (selaras backfill). Multi-cabang dalam satu perusahaan tetap memakai
 * kliring `1999-IBC`.
 */
trait ResolvesJournalCompany
{
    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function resolveJournalCompanyId(
        array $lines,
        int|string|null $headerBranchId,
        int|string|null $expectedCompanyId = null,
    ): ?int {
        $branchIds = [];
        if ($headerBranchId !== null && $headerBranchId !== '') {
            $branchIds[] = (int) $headerBranchId;
        }
        foreach ($lines as $line) {
            $lineBranchId = $line['branch_id'] ?? null;
            if ($lineBranchId !== null && $lineBranchId !== '') {
                $branchIds[] = (int) $lineBranchId;
            }
        }
        $branchIds = array_values(array_unique($branchIds));

        $companyIds = [];
        if ($expectedCompanyId !== null && $expectedCompanyId !== '') {
            $companyIds[] = (int) $expectedCompanyId;
        }

        $defaultCompanyId = null;
        if ($branchIds !== []) {
            $branchCompanies = Branch::query()->whereIn('id', $branchIds)->pluck('company_id', 'id');
            if ($branchCompanies->count() !== count($branchIds)) {
                throw ValidationException::withMessages([
                    'lines' => 'One or more journal branches could not be resolved.',
                ]);
            }
            foreach ($branchCompanies as $companyId) {
                $companyIds[] = $companyId !== null
                    ? (int) $companyId
                    : ($defaultCompanyId ??= JournalEntry::defaultCompanyId());
            }
        }

        $companyIds = array_values(array_unique($companyIds));
        if (count($companyIds) > 1) {
            throw ApiErrorException::translated(
                422,
                'journal_entry.cross_company_branch_mismatch',
                'journal_entry.cross_company_branch_mismatch',
            );
        }

        return $companyIds[0] ?? JournalEntry::defaultCompanyId();
    }
}
