<?php

namespace App\Actions\FiscalYears;

use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Database\Eloquent\Collection;

class GetPreferredFiscalYearAction
{
    /**
     * @param  Collection<int, FiscalYear>  $fiscalYears  Collection ordered by start_date desc.
     */
    public function execute(Collection $fiscalYears): ?FiscalYear
    {
        if ($fiscalYears->isEmpty()) {
            return null;
        }

        // One query for all candidate years instead of an exists() per year.
        /** @var array<int, int> $idsWithPostedEntries */
        $idsWithPostedEntries = JournalEntry::query()
            ->whereIn('fiscal_year_id', $fiscalYears->pluck('id')->all())
            ->where('status', 'posted')
            ->distinct()
            ->pluck('fiscal_year_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $withPostedEntries = array_flip($idsWithPostedEntries);

        $fiscalYearWithPostedEntries = $fiscalYears->first(
            static fn (FiscalYear $fiscalYear): bool => isset($withPostedEntries[$fiscalYear->id]),
        );

        if ($fiscalYearWithPostedEntries !== null) {
            return $fiscalYearWithPostedEntries;
        }

        return $fiscalYears->firstWhere('status', 'open') ?? $fiscalYears->first();
    }
}
