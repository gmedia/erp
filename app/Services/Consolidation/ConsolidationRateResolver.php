<?php

namespace App\Services\Consolidation;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Menghasilkan snapshot kurs per entitas untuk satu run konsolidasi (PSAK 10 / IAS 21, T4D-PR5, #1098).
 *
 * Dijalankan HANYA saat run dibuat; hasilnya dibekukan di `consolidation_runs.rate_snapshots` dan tidak
 * pernah dihitung ulang dari `exchange_rates`. Kurs = jumlah mata uang pelaporan per 1 mata uang fungsional.
 */
class ConsolidationRateResolver
{
    private const SCALE = ConsolidationMath::RATE_SCALE;

    public function __construct(private readonly ResolveExchangeRateAction $resolver) {}

    /**
     * @param  array{closing_rate?: string|null, average_rate?: string|null, historical_rate?: string|null}  $override
     * @return array<string, mixed>
     */
    public function snapshot(
        Company $company,
        string $effectiveOwnership,
        string $method,
        Currency $reporting,
        FiscalYear $fiscalYear,
        Carbon $asOfDate,
        int $rateCompanyId,
        array $override = [],
    ): array {
        $functional = $company->baseCurrency?->code;

        if ($functional === null) {
            throw ApiErrorException::translated(422, 'consolidation.functional_currency_missing', 'consolidation.functional_currency_missing', ['company' => $company->name]);
        }

        $base = [
            'company_id' => $company->id,
            'company_code' => $company->code,
            'company_name' => $company->name,
            'ownership_percentage' => $effectiveOwnership,
            'consolidation_method' => $method,
            'functional_currency_code' => $functional,
            'reporting_currency_code' => $reporting->code,
        ];

        if (strtoupper($functional) === strtoupper($reporting->code)) {
            $one = bcadd('1', '0', self::SCALE);

            return [...$base, 'closing_rate' => $one, 'average_rate' => $one, 'historical_rate' => $one, 'rate_as_of_date' => $asOfDate->toDateString()];
        }

        $closingRecord = null;
        $closing = $this->normalize($override['closing_rate'] ?? null);

        if ($closing === null) {
            $closingRecord = $this->resolver->resolveRecord($functional, $reporting->code, ExchangeRate::TYPE_COMMERCIAL_PSAK10, $asOfDate, null, $rateCompanyId);

            if ($closingRecord === null || bccomp((string) $closingRecord->rate, '0', self::SCALE) <= 0) {
                throw ApiErrorException::translated(422, 'consolidation.exchange_rate_missing', 'consolidation.exchange_rate_missing', [
                    'from' => $functional,
                    'to' => $reporting->code,
                    'date' => $asOfDate->toDateString(),
                ]);
            }

            $closing = bcadd((string) $closingRecord->rate, '0', self::SCALE);
        }

        $average = $this->normalize($override['average_rate'] ?? null)
            ?? $this->averageRate($functional, $reporting->code, $fiscalYear, $asOfDate, $rateCompanyId)
            ?? $closing;

        $historical = $this->normalize($override['historical_rate'] ?? null)
            ?? $this->normalize($company->acquisition_exchange_rate)
            ?? $this->acquisitionDateRate($functional, $reporting->code, $company->acquisition_date, $rateCompanyId)
            ?? $this->earliestRate($functional, $reporting->code, $asOfDate, $rateCompanyId)
            ?? $closing;

        return [
            ...$base,
            'closing_rate' => $closing,
            'average_rate' => $average,
            'historical_rate' => $historical,
            'rate_as_of_date' => $closingRecord?->effective_from?->toDateString() ?? $asOfDate->toDateString(),
        ];
    }

    /**
     * Kurs PSAK 10 pada tanggal akuisisi (bila ada dan > 0); null bila tidak ada kurs yang berlaku.
     */
    private function acquisitionDateRate(string $from, string $to, ?Carbon $acquisitionDate, int $rateCompanyId): ?string
    {
        if ($acquisitionDate === null) {
            return null;
        }

        $record = $this->resolver->resolveRecord($from, $to, ExchangeRate::TYPE_COMMERCIAL_PSAK10, $acquisitionDate, null, $rateCompanyId);

        return $record === null ? null : $this->normalize((string) $record->rate);
    }

    private function averageRate(string $from, string $to, FiscalYear $fiscalYear, Carbon $asOfDate, int $rateCompanyId): ?string
    {
        $rows = $this->rateQuery($from, $to, $rateCompanyId)
            ->where('effective_from', '>=', $fiscalYear->start_date->toDateString())
            ->where('effective_from', '<=', $asOfDate->toDateString())
            ->get(['effective_from', 'company_id', 'rate']);

        // Satu kurs per tanggal efektif: kurs perusahaan mengalahkan kurs global (tanpa bobot ganda).
        $perDate = [];
        foreach ($rows as $row) {
            $key = $row->effective_from->toDateString();
            if (! isset($perDate[$key]) || ($row->company_id !== null && $perDate[$key]['company_id'] === null)) {
                $perDate[$key] = ['company_id' => $row->company_id, 'rate' => (string) $row->rate];
            }
        }

        if ($perDate === []) {
            return null;
        }

        $sum = '0';
        foreach ($perDate as $entry) {
            $sum = bcadd($sum, $entry['rate'], 12);
        }

        return ConsolidationMath::round(bcdiv($sum, (string) count($perDate), 12), self::SCALE);
    }

    private function earliestRate(string $from, string $to, Carbon $asOfDate, int $rateCompanyId): ?string
    {
        $rate = $this->rateQuery($from, $to, $rateCompanyId)
            ->where('effective_from', '<=', $asOfDate->toDateString())
            ->reorder('effective_from')
            ->orderByRaw('company_id IS NULL')
            ->orderBy('id')
            ->value('rate');

        return $this->normalize($rate === null ? null : (string) $rate);
    }

    /**
     * @return Builder<ExchangeRate>
     */
    private function rateQuery(string $from, string $to, int $rateCompanyId)
    {
        return ExchangeRate::query()
            ->where('from_currency', strtoupper($from))
            ->where('to_currency', strtoupper($to))
            ->where('rate_type', ExchangeRate::TYPE_COMMERCIAL_PSAK10)
            ->whereNull('branch_id')
            ->where('rate', '>', 0)
            ->where(function ($query) use ($rateCompanyId): void {
                $query->where('company_id', $rateCompanyId)->orWhereNull('company_id');
            })
            ->orderBy('effective_from');
    }

    private function normalize(?string $rate): ?string
    {
        if ($rate === null || $rate === '' || ! is_numeric($rate) || bccomp($rate, '0', self::SCALE) <= 0) {
            return null;
        }

        return bcadd($rate, '0', self::SCALE);
    }
}
