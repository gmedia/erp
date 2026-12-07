<?php

namespace App\Actions\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\JournalEntry;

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
    protected function resolveJournalCompanyId(array $lines, int|string|null $headerBranchId): ?int
    {
        $branchIds = [];
        if ($headerBranchId !== null) {
            $branchIds[] = (int) $headerBranchId;
        }
        foreach ($lines as $line) {
            if (($line['branch_id'] ?? null) !== null) {
                $branchIds[] = (int) $line['branch_id'];
            }
        }

        $branchIds = array_values(array_unique($branchIds));
        if ($branchIds === []) {
            return JournalEntry::defaultCompanyId();
        }

        $defaultCompanyId = null;
        $companyIds = [];
        foreach (Branch::query()->whereIn('id', $branchIds)->pluck('company_id') as $companyId) {
            $companyIds[] = $companyId !== null
                ? (int) $companyId
                : ($defaultCompanyId ??= JournalEntry::defaultCompanyId());
        }

        $companyIds = array_values(array_unique($companyIds));
        if (count($companyIds) > 1) {
            throw ApiErrorException::translated(
                422,
                'journal_entry.cross_company_branch_not_allowed',
                'journal_entry.cross_company_branch_not_allowed',
            );
        }

        return $companyIds[0] ?? JournalEntry::defaultCompanyId();
    }
}
