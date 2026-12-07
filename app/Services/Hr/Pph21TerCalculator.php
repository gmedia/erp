<?php

namespace App\Services\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\Pph21ProgressiveBracket;
use App\Models\Pph21PtkpConfig;
use App\Models\Pph21TerBracket;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kalkulator PPh 21: TER bulanan (PP 58/2023 & PMK 168/2023) dan rekonsiliasi Desember (Pasal 17).
 *
 * - Seluruh tarif, lapisan, dan PTKP dibaca dari tabel bertanggal efektif. Tidak ada angka pajak
 *   yang di-hardcode di kode.
 * - Stateless untuk Octane. Tanpa `(float)`: aritmetika murni BCMath.
 * - Mode `gross_up`: tunjangan pajak T dicari sehingga TER(gross + T) == T. Iterasi dibatasi
 *   MAX_GROSS_UP_STEPS; tidak konvergen -> 422, tidak pernah loop tak hingga.
 */
class Pph21TerCalculator
{
    /** Kode metode perhitungan yang diterima. */
    public const METHOD_GROSS = 'gross';

    public const METHOD_GROSS_UP = 'gross_up';

    private const SCALE = 6;

    private const MONEY_SCALE = 0;

    /** Batas iterasi gross-up deterministik (cukup untuk melintasi lompatan lapisan TER). */
    private const MAX_GROSS_UP_STEPS = 50;

    /**
     * Penghasilan bruto bulanan -> PPh 21 TER bulan berjalan (bukan Desember).
     *
     * @return array{
     *     method: string,
     *     ptkp_code: string,
     *     ter_category: string,
     *     taxable_gross: string,
     *     tax_allowance: string,
     *     rate_percent: string,
     *     pph21: string,
     *     as_of_date: string
     * }
     */
    public function calculateMonthlyTer(
        string $taxableGross,
        string $ptkpCode,
        string $asOfDate,
        string $method = self::METHOD_GROSS,
    ): array {
        $this->assertNonNegativeDecimal($taxableGross, 'taxable_gross');
        $this->assertMethod($method);

        $ptkp = $this->resolvePtkp($ptkpCode, $asOfDate);
        $brackets = $this->terBracketsFor($ptkp->ter_category, $asOfDate);

        if ($method === self::METHOD_GROSS) {
            [$rate, $tax] = $this->terTax($taxableGross, $brackets);

            return $this->monthlyResult($method, $ptkp, $taxableGross, '0', $rate, $tax, $asOfDate);
        }

        $allowance = $this->solveGrossUp($taxableGross, $brackets);
        $grossWithAllowance = bcadd($taxableGross, $allowance, self::MONEY_SCALE);
        [$rate, $tax] = $this->terTax($grossWithAllowance, $brackets);

        return $this->monthlyResult($method, $ptkp, $taxableGross, $allowance, $rate, $tax, $asOfDate);
    }

    /**
     * Rekonsiliasi Desember (masa pajak terakhir) sesuai Pasal 17.
     *
     * @return array{
     *     method: string,
     *     ptkp_code: string,
     *     annual_gross: string,
     *     biaya_jabatan: string,
     *     ytd_employee_jht_jp: string,
     *     net_annual_income: string,
     *     annual_ptkp: string,
     *     pkp: string,
     *     annual_tax: string,
     *     ytd_pph21_paid: string,
     *     december_pph21: string,
     *     tax_allowance: string,
     *     as_of_date: string
     * }
     */
    public function calculateDecemberAnnualization(
        string $ytdTaxableGross,
        string $ytdEmployeeJhtJp,
        string $ytdPph21Paid,
        int $monthsWorked,
        string $ptkpCode,
        string $asOfDate,
        string $method = self::METHOD_GROSS,
    ): array {
        $this->assertNonNegativeDecimal($ytdTaxableGross, 'ytd_taxable_gross');
        $this->assertNonNegativeDecimal($ytdEmployeeJhtJp, 'ytd_employee_jht_jp');
        $this->assertNonNegativeDecimal($ytdPph21Paid, 'ytd_pph21_paid');
        $this->assertMethod($method);

        if ($monthsWorked < 1 || $monthsWorked > 12) {
            throw ApiErrorException::translated(422, 'pph21.months_worked_invalid', 'pph21.months_worked_invalid');
        }

        $ptkp = $this->resolvePtkp($ptkpCode, $asOfDate);
        $progressive = $this->progressiveBracketsFor($asOfDate);

        if ($method === self::METHOD_GROSS) {
            return $this->december(
                $method, $ptkp, $ytdTaxableGross, $ytdEmployeeJhtJp, $ytdPph21Paid, $monthsWorked, $progressive, '0', $asOfDate,
            );
        }

        $allowance = $this->solveDecemberGrossUp(
            $ytdTaxableGross, $ytdEmployeeJhtJp, $ytdPph21Paid, $monthsWorked, $ptkp, $progressive, $asOfDate,
        );

        return $this->december(
            $method,
            $ptkp,
            bcadd($ytdTaxableGross, $allowance, self::MONEY_SCALE),
            $ytdEmployeeJhtJp,
            $ytdPph21Paid,
            $monthsWorked,
            $progressive,
            $allowance,
            $asOfDate,
        );
    }

    /**
     * Tarif TER persen & PPh 21 bulanan = floor(bruto x tarif / 100) (rupiah penuh).
     *
     * @param  Collection<int, Pph21TerBracket>  $brackets
     * @return array{0: string, 1: string}
     */
    private function terTax(string $gross, Collection $brackets): array
    {
        $bracket = $this->matchTerBracket($gross, $brackets);
        $rate = (string) $bracket->rate_percent;
        $raw = bcdiv(bcmul($gross, $rate, self::SCALE), '100', self::SCALE);

        return [$rate, bcadd($raw, '0', self::MONEY_SCALE)];
    }

    /**
     * Mencari T sehingga TER(gross + T) == T. Mulai dari tebakan TER(gross), lalu iterasi deterministik.
     * Setiap langkah menghitung ulang TER, sehingga perpindahan lapisan ditangani secara alami.
     *
     * @param  Collection<int, Pph21TerBracket>  $brackets
     */
    private function solveGrossUp(string $gross, Collection $brackets): string
    {
        // Tebakan awal bentuk tertutup: T = r*G/(100-r) dengan r tarif lapisan TER untuk G.
        $lastRate = (string) $this->matchTerBracket($gross, $brackets)->rate_percent;
        $allowance = $this->closedFormEstimate($gross, $lastRate);

        for ($step = 0; $step < self::MAX_GROSS_UP_STEPS; $step++) {
            [$rate, $tax] = $this->terTax(bcadd($gross, $allowance, self::MONEY_SCALE), $brackets);

            if (bccomp($rate, $lastRate, self::SCALE) === 1) {
                // Gross+T melewati batas lapisan: iterasi kecil akan butuh puluhan langkah.
                // Lompat langsung dengan tebakan bentuk tertutup pada tarif lapisan baru; tetap monoton.
                $lastRate = $rate;
                $jump = $this->closedFormEstimate($gross, $rate);
                $allowance = bccomp($jump, $tax, self::MONEY_SCALE) >= 0 ? $jump : $tax;

                continue;
            }

            if (bccomp($tax, $allowance, self::MONEY_SCALE) === 0) {
                return $allowance;
            }

            // Di dalam lapisan yang sama: titik tetap T = TER(G+T) menuntaskan pembulatan ±1 Rp.
            $allowance = $tax;
        }

        throw ApiErrorException::translated(422, 'pph21.gross_up_not_converged', 'pph21.gross_up_not_converged');
    }

    /**
     * Gross-up Desember: cari T sehingga PPh Desember(gross + T) == T.
     *
     * Kurang potong (december > 0) menjadi tunjangan; lebih potong (december <= 0) berarti T = 0.
     *
     * @param  Collection<int, Pph21ProgressiveBracket>  $progressive
     */
    private function solveDecemberGrossUp(
        string $ytdGross,
        string $ytdJhtJp,
        string $ytdPaid,
        int $months,
        Pph21PtkpConfig $ptkp,
        Collection $progressive,
        string $asOfDate,
    ): string {
        $allowance = '0';

        for ($step = 0; $step < self::MAX_GROSS_UP_STEPS; $step++) {
            $candidate = bcadd($ytdGross, $allowance, self::MONEY_SCALE);
            $result = $this->december(
                self::METHOD_GROSS_UP, $ptkp, $candidate, $ytdJhtJp, $ytdPaid, $months, $progressive, $allowance, $asOfDate,
            );
            $next = $this->maxZero($result['december_pph21']);

            if (bccomp($next, $allowance, self::MONEY_SCALE) === 0) {
                return $allowance;
            }

            $allowance = $next;
        }

        throw ApiErrorException::translated(422, 'pph21.gross_up_not_converged', 'pph21.gross_up_not_converged');
    }

    /**
     * T = floor(r * G / (100 - r)): titik awal gross-up mendekati solusi, sehingga konvergen cepat.
     */
    private function closedFormEstimate(string $gross, string $ratePercent): string
    {
        $denominator = bcsub('100', $ratePercent, self::SCALE);

        if (bccomp($denominator, '0', self::SCALE) !== 1) {
            return '0';
        }

        return bcdiv(bcmul($gross, $ratePercent, self::SCALE), $denominator, self::MONEY_SCALE);
    }

    /**
     * @param  Collection<int, Pph21ProgressiveBracket>  $progressive
     * @return array<string, mixed>
     */
    private function december(
        string $method,
        Pph21PtkpConfig $ptkp,
        string $ytdGross,
        string $ytdJhtJp,
        string $ytdPaid,
        int $months,
        Collection $progressive,
        string $allowance,
        string $asOfDate,
    ): array {
        $biayaJabatan = $this->biayaJabatan($ytdGross, $months, $ptkp);
        $net = $this->maxZero(bcsub(bcsub($ytdGross, $biayaJabatan, self::MONEY_SCALE), $ytdJhtJp, self::MONEY_SCALE));
        $annualPtkp = (string) $ptkp->annual_ptkp_amount;
        $pkp = $this->floorToThousand($this->maxZero(bcsub($net, $annualPtkp, self::MONEY_SCALE)));
        $annualTax = $this->progressiveTax($pkp, $progressive);
        $december = bcsub($annualTax, $ytdPaid, self::MONEY_SCALE);

        return [
            'method' => $method,
            'ptkp_code' => $ptkp->ptkp_code,
            'annual_gross' => $ytdGross,
            'biaya_jabatan' => $biayaJabatan,
            'ytd_employee_jht_jp' => $ytdJhtJp,
            'net_annual_income' => $net,
            'annual_ptkp' => $annualPtkp,
            'pkp' => $pkp,
            'annual_tax' => $annualTax,
            'ytd_pph21_paid' => $ytdPaid,
            'december_pph21' => $december,
            'tax_allowance' => $allowance,
            'as_of_date' => $asOfDate,
        ];
    }

    /**
     * Biaya Jabatan = min(bruto x tarif%, min(bulan x cap bulanan, cap tahunan)).
     */
    private function biayaJabatan(string $ytdGross, int $months, Pph21PtkpConfig $ptkp): string
    {
        $rate = (string) $ptkp->biaya_jabatan_rate_percent;
        $percent = bcdiv(bcmul($ytdGross, $rate, self::SCALE), '100', self::MONEY_SCALE);

        $monthlyCap = bcmul((string) $ptkp->biaya_jabatan_monthly_cap, (string) $months, self::MONEY_SCALE);
        $annualCap = (string) $ptkp->biaya_jabatan_annual_cap;
        $cap = bccomp($monthlyCap, $annualCap, self::MONEY_SCALE) === -1 ? $monthlyCap : $annualCap;

        $result = bccomp($percent, $cap, self::MONEY_SCALE) === -1 ? $percent : $cap;

        // Cap berasal dari kolom decimal(15,2) dan bisa berskala 2; normalkan ke rupiah utuh.
        return bcadd($result, '0', self::MONEY_SCALE);
    }

    /**
     * Pasal 17 ayat (4): PKP dibulatkan ke bawah ke ribuan penuh.
     */
    private function floorToThousand(string $value): string
    {
        $thousands = bcdiv($value, '1000', self::MONEY_SCALE);

        return bcmul($thousands, '1000', self::MONEY_SCALE);
    }

    /**
     * Pajak progresif Pasal 17 atas PKP. Setiap lapisan dihitung dengan BCMath dari batas bawah ke atas.
     *
     * @param  Collection<int, Pph21ProgressiveBracket>  $brackets
     */
    private function progressiveTax(string $pkp, Collection $brackets): string
    {
        $tax = '0';

        foreach ($brackets as $bracket) {
            $from = (string) $bracket->taxable_from;

            if (bccomp($pkp, $from, self::MONEY_SCALE) !== 1) {
                continue;
            }

            $upper = $bracket->taxable_to !== null && bccomp($pkp, (string) $bracket->taxable_to, self::MONEY_SCALE) === 1
                ? (string) $bracket->taxable_to
                : $pkp;

            $slice = bcsub($upper, $from, self::MONEY_SCALE);
            $tax = bcadd($tax, bcdiv(bcmul($slice, (string) $bracket->rate_percent, self::SCALE), '100', self::SCALE), self::SCALE);
        }

        return bcadd($tax, '0', self::MONEY_SCALE);
    }

    /**
     * @return array<string, mixed>
     */
    private function monthlyResult(
        string $method,
        Pph21PtkpConfig $ptkp,
        string $taxableGross,
        string $allowance,
        string $rate,
        string $tax,
        string $asOfDate,
    ): array {
        return [
            'method' => $method,
            'ptkp_code' => $ptkp->ptkp_code,
            'ter_category' => $ptkp->ter_category,
            'taxable_gross' => $taxableGross,
            'tax_allowance' => $allowance,
            'rate_percent' => $rate,
            'pph21' => $tax,
            'as_of_date' => $asOfDate,
        ];
    }

    /**
     * @param  Collection<int, Pph21TerBracket>  $brackets
     */
    private function matchTerBracket(string $gross, Collection $brackets): Pph21TerBracket
    {
        foreach ($brackets as $bracket) {
            $from = (string) $bracket->gross_from;
            $to = $bracket->gross_to !== null ? (string) $bracket->gross_to : null;

            // Lapisan TER berbatas bawah eksklusif (`> from`) kecuali lapisan pertama (`from` = 0).
            $aboveFrom = bccomp($gross, $from, self::SCALE) === 1
                || (bccomp($from, '0', self::SCALE) === 0 && bccomp($gross, '0', self::SCALE) === 0);

            if (! $aboveFrom) {
                continue;
            }

            if ($to === null || bccomp($gross, $to, self::SCALE) !== 1) {
                return $bracket;
            }
        }

        throw ApiErrorException::translated(422, 'pph21.ter_bracket_missing', 'pph21.ter_bracket_missing');
    }

    private function resolvePtkp(string $ptkpCode, string $asOfDate): Pph21PtkpConfig
    {
        $config = Pph21PtkpConfig::query()
            ->where('ptkp_code', $ptkpCode)
            ->effectiveOn($asOfDate)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($config === null) {
            throw ApiErrorException::translated(422, 'pph21.ptkp_config_missing', 'pph21.ptkp_config_missing', [
                'ptkp_code' => $ptkpCode,
                'date' => $asOfDate,
            ]);
        }

        return $config;
    }

    /**
     * @return Collection<int, Pph21TerBracket>
     */
    private function terBracketsFor(string $category, string $asOfDate): Collection
    {
        $brackets = Pph21TerBracket::query()
            ->where('category', $category)
            ->effectiveOn($asOfDate)
            ->orderBy('gross_from')
            ->get();

        if ($brackets->isEmpty()) {
            throw ApiErrorException::translated(422, 'pph21.ter_bracket_missing', 'pph21.ter_bracket_missing');
        }

        return $brackets;
    }

    /**
     * @return Collection<int, Pph21ProgressiveBracket>
     */
    private function progressiveBracketsFor(string $asOfDate): Collection
    {
        $brackets = Pph21ProgressiveBracket::query()
            ->effectiveOn($asOfDate)
            ->orderBy('taxable_from')
            ->get();

        if ($brackets->isEmpty()) {
            throw ApiErrorException::translated(422, 'pph21.progressive_bracket_missing', 'pph21.progressive_bracket_missing');
        }

        return $brackets;
    }

    private function maxZero(string $value): string
    {
        return bccomp($value, '0', self::MONEY_SCALE) === -1 ? '0' : $value;
    }

    private function assertMethod(string $method): void
    {
        if ($method !== self::METHOD_GROSS && $method !== self::METHOD_GROSS_UP) {
            throw ApiErrorException::translated(422, 'pph21.method_invalid', 'pph21.method_invalid');
        }
    }

    private function assertNonNegativeDecimal(string $value, string $field): void
    {
        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            throw ApiErrorException::translated(422, 'pph21.invalid_amount', 'pph21.invalid_amount', ['field' => $field]);
        }
    }
}
