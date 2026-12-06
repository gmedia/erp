<?php

namespace App\Actions\Currency;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Resolusi kurs untuk satu tanggal (T2A-PR1, #990).
 *
 * Aturan:
 * - Mata uang sama menghasilkan '1.000000' tanpa lookup.
 * - Jenis kurs (`rate_type`) dipisah ketat: `commercial_psak10` dan `tax_kmk` tidak pernah saling fallback.
 * - Isolasi perusahaan: `company_id` = perusahaan yang diminta (atau diturunkan dari cabang, lalu
 *   DEFAULT_COMPANY_ID), ditambah baris global `company_id IS NULL`. Tidak pernah bocor ke perusahaan lain.
 * - Prioritas: baris `branch_id` yang diminta, lalu baris global (`branch_id IS NULL`); lalu baris
 *   `company_id` spesifik, lalu `company_id IS NULL`.
 * - Di antara kandidat, ambil `effective_from` terbaru, lalu `id` terbesar.
 * - Tidak ditemukan = ApiErrorException `fx.rate_not_found` (422).
 * - Kurs <= 0 = ApiErrorException `fx.rate_invalid` (422), fail-closed.
 */
class ResolveExchangeRateAction
{
    private const SCALE = 6;

    public function execute(
        string $fromCurrency,
        string $toCurrency = Currency::BASE_IDR,
        string $rateType = ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        Carbon|string|null $date = null,
        ?int $branchId = null,
        ?int $companyId = null,
    ): string {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === '' || $to === '') {
            throw new InvalidArgumentException('Currency code must not be empty.');
        }

        if (! in_array($rateType, ExchangeRate::RATE_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported exchange rate type [{$rateType}].");
        }

        if ($from === $to) {
            return '1.000000';
        }

        $asOfDate = $this->resolveDate($date)->toDateString();
        $winner = $this->findWinningRecord($from, $to, $rateType, $asOfDate, $branchId, $companyId);

        if ($winner === null) {
            throw ApiErrorException::translated(
                422,
                'fx.rate_not_found',
                'fx.rate_not_found',
                ['from' => $from, 'to' => $to, 'date' => $asOfDate],
            );
        }

        $formatted = bcadd((string) $winner->rate, '0', self::SCALE);

        // Fail-closed: kurs nol/negatif tidak boleh jatuh diam-diam ke kurs lama.
        if (bccomp($formatted, '0', self::SCALE) <= 0) {
            throw ApiErrorException::translated(
                422,
                'fx.rate_invalid',
                'fx.rate_invalid',
                ['from' => $from, 'to' => $to, 'date' => $asOfDate],
            );
        }

        return $formatted;
    }

    /**
     * Baris kurs pemenang untuk permintaan yang sama dengan {@see execute()}, termasuk metadata
     * (ulid, rentang efektif, sumber). Mengembalikan null bila tidak ada kurs; tidak melempar error.
     *
     * @throws InvalidArgumentException
     */
    public function resolveRecord(
        string $fromCurrency,
        string $toCurrency,
        string $rateType,
        Carbon|string|null $date = null,
        ?int $branchId = null,
        ?int $companyId = null,
    ): ?ExchangeRate {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === '' || $to === '') {
            throw new InvalidArgumentException('Currency code must not be empty.');
        }

        if (! in_array($rateType, ExchangeRate::RATE_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported exchange rate type [{$rateType}].");
        }

        if ($from === $to) {
            return null;
        }

        return $this->findWinningRecord(
            $from,
            $to,
            $rateType,
            $this->resolveDate($date)->toDateString(),
            $branchId,
            $companyId,
        );
    }

    /**
     * Satu query untuk endpoint resolve: mengembalikan kurs terhitung beserta baris pemenangnya
     * (null bila mata uang sama atau tidak ada kurs). Tetap melempar fx.rate_not_found / fx.rate_invalid.
     *
     * @return array{rate: string, record: ExchangeRate|null}
     *
     * @throws InvalidArgumentException
     */
    public function resolveWithRecord(
        string $fromCurrency,
        string $toCurrency,
        string $rateType,
        Carbon|string|null $date = null,
        ?int $branchId = null,
        ?int $companyId = null,
    ): array {
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));

        if ($from === '' || $to === '') {
            throw new InvalidArgumentException('Currency code must not be empty.');
        }

        if (! in_array($rateType, ExchangeRate::RATE_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported exchange rate type [{$rateType}].");
        }

        if ($from === $to) {
            return ['rate' => '1.000000', 'record' => null];
        }

        $asOfDate = $this->resolveDate($date)->toDateString();
        $winner = $this->findWinningRecord($from, $to, $rateType, $asOfDate, $branchId, $companyId);

        if ($winner === null) {
            throw ApiErrorException::translated(
                422,
                'fx.rate_not_found',
                'fx.rate_not_found',
                ['from' => $from, 'to' => $to, 'date' => $asOfDate],
            );
        }

        $formatted = bcadd((string) $winner->rate, '0', self::SCALE);

        // Fail-closed: kurs nol/negatif tidak boleh jatuh diam-diam ke kurs lama.
        if (bccomp($formatted, '0', self::SCALE) <= 0) {
            throw ApiErrorException::translated(
                422,
                'fx.rate_invalid',
                'fx.rate_invalid',
                ['from' => $from, 'to' => $to, 'date' => $asOfDate],
            );
        }

        return ['rate' => $formatted, 'record' => $winner];
    }

    private function findWinningRecord(
        string $from,
        string $to,
        string $rateType,
        string $asOfDate,
        ?int $branchId,
        ?int $companyId,
    ): ?ExchangeRate {
        $resolvedCompanyId = $companyId
            ?? ($branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null)
            ?? ExchangeRate::DEFAULT_COMPANY_ID;

        return ExchangeRate::query()
            ->where('from_currency', $from)
            ->where('to_currency', $to)
            ->where('rate_type', $rateType)
            ->where('effective_from', '<=', $asOfDate)
            ->where(function ($query) use ($asOfDate): void {
                $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $asOfDate);
            })
            ->where(fn ($query) => $query->where(function ($inner) use ($resolvedCompanyId): void {
                $inner->where('company_id', $resolvedCompanyId)->orWhereNull('company_id');
            }))
            ->where(function ($query) use ($branchId): void {
                $query->whereNull('branch_id');

                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->orderByRaw('CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN company_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    private function resolveDate(Carbon|string|null $date): Carbon
    {
        if ($date instanceof Carbon) {
            return $date->copy()->startOfDay();
        }

        return $date === null
            ? Carbon::today()
            : Carbon::parse($date)->startOfDay();
    }
}
