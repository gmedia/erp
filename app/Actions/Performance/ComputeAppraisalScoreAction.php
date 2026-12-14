<?php

namespace App\Actions\Performance;

use App\Exceptions\ApiErrorException;
use App\Support\Accounting\BcMath;

/**
 * Hitung nilai tertimbang KPI secara presisi (BCMath, tanpa float) (T6D-PR3, #1393).
 *
 * weighted = (score / max_score) * weight      (hasil dibulatkan 2 desimal; bobot adalah bagian dari 100)
 * total    = Σ weighted                          (dibulatkan 2 desimal)
 *
 * Dengan bobot total 100 dan score == max_score, total = 100. Bobot aktif wajib berjumlah tepat
 * 100 sebelum siklus diaktifkan (422 `performance.weight_sum_invalid`).
 */
class ComputeAppraisalScoreAction
{
    /** Skala internal sebelum pembulatan akhir. */
    private const INTERNAL_SCALE = 8;

    private const OUTPUT_SCALE = 2;

    private const REQUIRED_WEIGHT_TOTAL = '100';

    /**
     * @param  iterable<array{score: string|int|float, max_score: string|int|float, weight: string|int|float}>  $lines
     * @return array{total: string, weighted: list<string>}
     */
    public function handle(iterable $lines): array
    {
        $total = '0';
        $weighted = [];

        foreach ($lines as $line) {
            $weightedScore = $this->weightedScore(
                $this->decimal($line['score']),
                $this->decimal($line['max_score']),
                $this->decimal($line['weight']),
            );

            $weighted[] = $weightedScore;
            $total = bcadd($total, $weightedScore, self::INTERNAL_SCALE);
        }

        return [
            'total' => BcMath::round($total, self::OUTPUT_SCALE),
            'weighted' => $weighted,
        ];
    }

    /**
     * Pastikan total bobot aktif tepat 100 (dipanggil saat aktivasi siklus).
     *
     * @param  iterable<string|int|float>  $weights
     */
    public function assertWeightsSumTo100(iterable $weights): void
    {
        $sum = '0';

        foreach ($weights as $weight) {
            $sum = bcadd($sum, $this->decimal($weight), self::INTERNAL_SCALE);
        }

        if (bccomp($sum, self::REQUIRED_WEIGHT_TOTAL, self::INTERNAL_SCALE) !== 0) {
            throw ApiErrorException::translated(422, 'performance.weight_sum_invalid', 'performance.weight_sum_invalid');
        }
    }

    private function weightedScore(string $score, string $maxScore, string $weight): string
    {
        // max_score wajib > 0; nilai nol/negatif ditolak (validasi FormRequest juga menjaga ini).
        if (bccomp($maxScore, '0', self::INTERNAL_SCALE) <= 0) {
            throw ApiErrorException::translated(422, 'performance.max_score_invalid', 'performance.max_score_invalid');
        }

        // Rasio pencapaian (0..1) dikali bobot (bagian dari 100). Dengan bobot total 100 dan score == max_score,
        // total = 100. Tidak ada faktor 100 tambahan (itu menggandakan skala total).
        $ratio = bcdiv($score, $maxScore, self::INTERNAL_SCALE);

        return BcMath::round(bcmul($ratio, $weight, self::INTERNAL_SCALE), self::OUTPUT_SCALE);
    }

    /**
     * Normalisasi nilai desimal menjadi string BCMath (tanpa notasi ilmiah float).
     */
    private function decimal(string|int|float $value): string
    {
        return is_float($value) ? number_format($value, self::INTERNAL_SCALE, '.', '') : (string) $value;
    }
}
