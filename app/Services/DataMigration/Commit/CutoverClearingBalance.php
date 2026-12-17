<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Account;
use App\Models\JournalEntryLine;
use App\Models\MigrationBatch;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Support\Company\CompanyQueryScope;

/**
 * Saldo 39900 (Opening Balance Clearing) hasil posting jurnal `opening` milik sekumpulan batch cutover
 * (T7A-PR4, #1600), per cabang. Dipakai sebagai verifikasi pasca-commit (harus 0.00 per cabang) dan pasca-rollback
 * (jurnal asli + pembalik saling meniadakan).
 */
final class CutoverClearingBalance
{
    /**
     * @param  iterable<MigrationBatch>|null  $batches  null = seluruh jurnal `CUTOVER-OB-*` perusahaan
     * @return array<int, string> branch_id => debit - credit (2 desimal)
     */
    public function netByBranch(int $companyId, ?iterable $batches = null): array
    {
        $references = null;

        if ($batches !== null) {
            $references = [];

            foreach ($batches as $batch) {
                $references[] = OpeningJournalPoster::batchReference($batch);
            }
        }

        $clearingIds = Account::query()->where('code', CutoverAccountResolver::CLEARING_CODE)->pluck('id')->all();

        if ($references === [] || $clearingIds === []) {
            return [];
        }

        $query = JournalEntryLine::query()
            ->toBase()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.journal_type', OpeningJournalPoster::JOURNAL_TYPE)
            ->whereIn('journal_entry_lines.account_id', $clearingIds)
            ->where(function ($scope) use ($references): void {
                if ($references === null) {
                    $scope->where(
                        'journal_entries.reference',
                        'like',
                        addcslashes(OpeningJournalPoster::REFERENCE_PREFIX, '%_\\') . '%',
                    );

                    return;
                }

                foreach ($references as $reference) {
                    $scope->orWhere('journal_entries.reference', $reference)
                        ->orWhere('journal_entries.reference', 'like', addcslashes($reference, '%_\\') . '-%');
                }
            })
            ->groupBy('journal_entry_lines.branch_id')
            ->selectRaw(
                'journal_entry_lines.branch_id as branch_id, '
                . 'COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as net',
            );

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);

        $result = [];

        foreach ($query->get() as $row) {
            $result[(int) $row->branch_id] = bcadd((string) $row->net, '0', 2);
        }

        ksort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @param  array<int, string>  $net
     */
    public function allZero(array $net): bool
    {
        foreach ($net as $amount) {
            if (bccomp($amount, '0.00', 2) !== 0) {
                return false;
            }
        }

        return true;
    }
}
