<?php

namespace App\Services\Currency;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Kalkulator FX dokumen transaksi (T2A-PR3, #1008). Stateless dan aman untuk Octane.
 *
 * - Kurs komersial (PSAK 10) untuk dokumen akuntansi; TIDAK pernah memakai kurs KMK.
 * - Seluruh aritmetika uang memakai bcmath (tanpa float). Pembulatan half-up (away from zero)
 *   ke 2 desimal, sesuai standar pembulatan IDR.
 */
class DocumentFxCalculator
{
    private const RATE_SCALE = 6;

    private const MONEY_SCALE = 2;

    private const WORK_SCALE = 8;

    private const PLAIN_RATE_PATTERN = '/^\d{1,12}(\.\d{1,6})?\z/';

    private const PLAIN_AMOUNT_PATTERN = '/^-?\d{1,16}(\.\d{1,8})?\z/';

    public function __construct(
        private readonly ResolveExchangeRateAction $resolver,
    ) {}

    /**
     * Validasi kurs eksplisit: plain decimal positif, maksimal 6 desimal, tanpa notasi ilmiah.
     * Dipakai bersama oleh kalkulator dokumen dan Kurs Pajak KMK (satu sumber kebenaran).
     */
    public static function validatedRateOrFail(string $rate, string $code, Carbon|string $date): string
    {
        $trimmed = trim($rate);

        if (preg_match(self::PLAIN_RATE_PATTERN, $trimmed) !== 1 || bccomp($trimmed, '0', self::RATE_SCALE) <= 0) {
            throw self::rateInvalidError($code, $date);
        }

        return bcadd($trimmed, '0', self::RATE_SCALE);
    }

    public static function rateInvalidError(string $code, Carbon|string $date, ?string $functionalCurrency = null): ApiErrorException
    {
        $asOf = $date instanceof Carbon ? $date->toDateString() : (string) $date;

        return ApiErrorException::translated(422, 'fx.rate_invalid', 'fx.rate_invalid', [
            'from' => $code,
            'to' => self::normalizeFunctional($functionalCurrency),
            'date' => $asOf,
        ]);
    }

    /**
     * Mata uang fungsional perusahaan (`companies.base_currency_id`); IDR bila perusahaan tidak ada
     * atau belum menetapkannya (T4D-PR3a, #1082). Stateless: dibaca per pemanggilan.
     */
    public static function functionalCurrencyFor(?int $companyId): string
    {
        if ($companyId === null) {
            return Currency::BASE_IDR;
        }

        $code = Company::query()->whereKey($companyId)->first()?->baseCurrency?->code;

        return self::normalizeFunctional($code);
    }

    private static function normalizeFunctional(?string $functionalCurrency): string
    {
        $code = strtoupper(trim((string) $functionalCurrency));

        return $code === '' ? Currency::BASE_IDR : $code;
    }

    /**
     * @param  string|null  $functionalCurrency  Mata uang fungsional perusahaan (null = IDR, tanpa perubahan).
     *                                           Dokumen bermata uang fungsional selalu berkurs 1.000000
     *                                           (tanpa konversi ganda ke IDR pada entitas anak non-IDR).
     */
    public function resolveCommercialRate(
        string $currency,
        Carbon|string $date,
        ?int $branchId = null,
        ?int $companyId = null,
        ?string $explicitRate = null,
        ?string $functionalCurrency = null,
    ): string {
        $code = strtoupper(trim($currency));
        $functional = self::normalizeFunctional($functionalCurrency);

        if ($code === $functional) {
            if ($explicitRate !== null && bccomp(self::validatedRateOrFail($explicitRate, $code, $date), '1', self::RATE_SCALE) !== 0) {
                throw self::rateInvalidError($code, $date, $functional);
            }

            return '1.000000';
        }

        if ($explicitRate !== null) {
            return self::validatedRateOrFail($explicitRate, $code, $date);
        }

        return $this->resolver->execute(
            $code,
            $functional,
            ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            $date,
            $branchId,
            $companyId,
        );
    }

    /**
     * Nilai dasar IDR = amount * exchange_rate, dibulatkan half-up ke 2 desimal.
     */
    public function toBaseAmount(string|int|float $amount, string $exchangeRate): string
    {
        $product = bcmul($this->plainAmount($amount), $this->plainAmount($exchangeRate), self::WORK_SCALE);

        return $this->roundHalfUp($product);
    }

    /**
     * @return array{exchange_rate: string, base_subtotal: string, base_tax_amount: string, base_grand_total: string}
     */
    public function computeTotals(
        string $currency,
        string $exchangeRate,
        string $subtotal,
        string $taxAmount,
        string $grandTotal,
        ?string $functionalCurrency = null,
    ): array {
        $rate = $this->normalizeRateForTotals($currency, $exchangeRate, $functionalCurrency);

        return [
            'exchange_rate' => $rate,
            'base_subtotal' => $this->toBaseAmount($subtotal, $rate),
            'base_tax_amount' => $this->toBaseAmount($taxAmount, $rate),
            'base_grand_total' => $this->toBaseAmount($grandTotal, $rate),
        ];
    }

    private function normalizeRateForTotals(string $currency, string $exchangeRate, ?string $functionalCurrency = null): string
    {
        $code = strtoupper(trim($currency));
        $functional = self::normalizeFunctional($functionalCurrency);

        if ($code === $functional) {
            if (bccomp(self::validatedRateOrFail($exchangeRate, $code, Carbon::today()), '1', self::RATE_SCALE) !== 0) {
                throw self::rateInvalidError($code, Carbon::today(), $functional);
            }

            return '1.000000';
        }

        return self::validatedRateOrFail($exchangeRate, $code, Carbon::today());
    }

    private function plainAmount(string|int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $text = is_string($value) ? trim($value) : $this->floatToPlain((float) $value);

        if (preg_match(self::PLAIN_AMOUNT_PATTERN, $text) !== 1) {
            throw new InvalidArgumentException('Amount must be a plain decimal number.');
        }

        return $text;
    }

    /**
     * Float ke string desimal biasa; mencegah notasi ilmiah (mis. 1.0E-5) yang tidak aman untuk bcmath.
     */
    private function floatToPlain(float $value): string
    {
        $plain = rtrim(rtrim(number_format($value, self::WORK_SCALE, '.', ''), '0'), '.');

        return $plain === '' || $plain === '-' ? '0' : $plain;
    }

    /**
     * Half-up (away from zero) ke 2 desimal dengan aritmetika string.
     */
    private function roundHalfUp(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $magnitude = bcadd(ltrim($value, '-'), '0.005', self::WORK_SCALE);
        $rounded = bcadd($magnitude, '0', self::MONEY_SCALE);

        if ($negative && bccomp($rounded, '0', self::MONEY_SCALE) !== 0) {
            return '-' . $rounded;
        }

        return $rounded;
    }
}
