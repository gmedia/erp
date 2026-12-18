<?php

namespace App\Actions\Consolidation;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Services\Consolidation\ConsolidationGroupResolver;
use App\Services\Consolidation\ConsolidationRateResolver;
use App\Support\Accounting\BookQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Membuat dan menjalankan satu konsolidasi grup (T4D-PR5, #1098).
 *
 * Saat run dibuat: (1) hierarki grup ditelusuri dari induk, (2) kurs per entitas dibekukan ke
 * `rate_snapshots` (PSAK 10; tidak pernah ditimpa), (3) laporan dihitung dan snapshot-nya disimpan.
 * Hanya entitas bermetode `full` yang dikonsolidasi; `equity`/`none` dikecualikan dari laporan.
 */
class RunConsolidationAction
{
    public function __construct(
        private readonly ConsolidationGroupResolver $groups,
        private readonly ConsolidationRateResolver $rates,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly RecomputeConsolidationAction $recompute,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): ConsolidationRun
    {
        $parent = Company::query()->with('baseCurrency')->findOrFail((int) $validated['parent_company_id']);
        $fiscalYear = FiscalYear::query()->findOrFail((int) $validated['fiscal_year_id']);
        $reporting = Currency::query()->findOrFail((int) $validated['reporting_currency_id']);
        $asOfDate = Carbon::parse((string) $validated['as_of_date'])->startOfDay();
        $bookCode = BookQueryScope::normalizeBookCode(
            is_string($validated['book_code'] ?? null) ? $validated['book_code'] : 'STATUTORY',
        );

        if (! $parent->is_active) {
            throw ApiErrorException::translated(422, 'consolidation.parent_company_inactive', 'consolidation.parent_company_inactive');
        }

        if (! $reporting->is_active) {
            throw ApiErrorException::translated(422, 'consolidation.reporting_currency_inactive', 'consolidation.reporting_currency_inactive');
        }

        if ($asOfDate->lt($fiscalYear->start_date->copy()->startOfDay()) || $asOfDate->gt($fiscalYear->end_date->copy()->startOfDay())) {
            throw ApiErrorException::translated(422, 'consolidation.as_of_date_outside_fiscal_year', 'consolidation.as_of_date_outside_fiscal_year');
        }

        $duplicate = ConsolidationRun::query()
            ->where('parent_company_id', $parent->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereDate('as_of_date', $asOfDate->toDateString())
            ->where('reporting_currency_id', $reporting->id)
            ->where('book_code', $bookCode)
            ->exists();

        if ($duplicate) {
            throw $this->duplicateError();
        }

        $snapshots = $this->snapshots($parent, $fiscalYear, $reporting, $asOfDate, (array) ($validated['rate_overrides'] ?? []));

        try {
            return TransactionRetrier::run(function () use ($validated, $parent, $fiscalYear, $reporting, $asOfDate, $bookCode, $snapshots): ConsolidationRun {
                $run = ConsolidationRun::query()->create([
                    'run_number' => $this->numbers->execute(
                        documentType: ConsolidationRun::DOCUMENT_TYPE,
                        prefix: ConsolidationRun::DOCUMENT_PREFIX,
                        branchId: null,
                        date: $asOfDate,
                        companyId: $parent->id,
                        existingModel: ConsolidationRun::class,
                        numberColumn: 'run_number',
                    ),
                    'parent_company_id' => $parent->id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'as_of_date' => $asOfDate->toDateString(),
                    'reporting_currency_id' => $reporting->id,
                    'book_code' => $bookCode,
                    'status' => ConsolidationRun::STATUS_COMPLETED,
                    'rate_snapshots' => $snapshots,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
                ]);

                return $this->recompute->execute($run);
            }, 'concurrency.conflict');
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateError();
        }
    }

    /**
     * @param  array<int|string, mixed>  $overrides  company_id => {closing_rate, average_rate, historical_rate}
     * @return list<array<string, mixed>>
     */
    private function snapshots(Company $parent, FiscalYear $fiscalYear, Currency $reporting, Carbon $asOfDate, array $overrides): array
    {
        $snapshots = [];

        foreach ($this->groups->resolve($parent) as $entry) {
            if ($entry['method'] !== Company::CONSOLIDATION_FULL) {
                continue;
            }

            $override = $overrides[$entry['company']->id] ?? [];

            $snapshots[] = $this->rates->snapshot(
                $entry['company'],
                $entry['effective_ownership'],
                $entry['method'],
                $reporting,
                $fiscalYear,
                $asOfDate,
                $parent->id,
                is_array($override) ? $override : [],
            );
        }

        return $snapshots;
    }

    private function duplicateError(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'consolidation.run_already_exists', 'consolidation.run_already_exists');
    }
}
