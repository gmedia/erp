<?php

namespace App\Actions\Currency;

use App\Exceptions\ApiErrorException;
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
 * - Prioritas: baris dengan `branch_id` yang diminta, lalu baris global (`branch_id IS NULL`).
 * - Di antara kandidat, ambil `effective_from` terbaru, lalu `id` terbesar.
 * - Tidak ditemukan = ApiErrorException `fx.rate_not_found` (422).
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

        if ($from === $to) {
            return '1.000000';
        }

        if (! in_array($rateType, ExchangeRate::RATE_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported exchange rate type [{$rateType}].");
        }

        $asOf = $this->resolveDate($date);

        $rate = ExchangeRate::query()
            ->where('from_currency', $from)
            ->where('to_currency', $to)
            ->where('rate_type', $rateType)
            ->where('effective_from', '<=', $asOf)
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $asOf);
            })
            ->when($companyId !== null, fn ($query) => $query->where(function ($inner) use ($companyId): void {
                $inner->where('company_id', $companyId)->orWhereNull('company_id');
            }))
            ->where(function ($query) use ($branchId): void {
                $query->whereNull('branch_id');

                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->orderByRaw('CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->value('rate');

        if ($rate === null) {
            throw ApiErrorException::translated(
                422,
                'fx.rate_not_found',
                'fx.rate_not_found',
                ['from' => $from, 'to' => $to, 'date' => $asOf->toDateString()],
            );
        }

        return bcadd((string) $rate, '0', self::SCALE);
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
