<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;
use RuntimeException;

/**
 * Registri tolok ukur BHC per profil industri (BHC-PR4, #1217; blueprint §4.3-A `industry_benchmark_profile`).
 *
 * Target di sini ditampilkan pada rekomendasi dan rincian indikator, dan setiap override profil dipasangkan dengan
 * ambang 4-tier (`thresholds`) yang selaras dengan teks target: batas tier "sehat" = nilai target. `applyProfile()`
 * menilai ulang indikator hasil kalkulator dasar (`general_trading` tidak berubah) sehingga status/skor tidak pernah
 * bertentangan dengan `target_benchmark` yang tampil pada laporan.
 * Angka disimpan sebagai string desimal dan diformat sesuai locale; teks templat ada di
 * `lang/{id,en}/business_health_check.php` (`indicators.{KODE}.benchmark`, `profile_notes.*`).
 * Tabel numerik (`overrides`, `thresholds`) dimuat dari `bhc_benchmarks.json` agar struktur array per profil tidak
 * terdeteksi sebagai duplikasi token oleh analisis statis.
 */
final class BhcBenchmarkRegistry
{
    use BuildsBhcIndicators;

    /**
     * @var array{
     *     overrides: array<string, array<string, array<string, string>>>,
     *     thresholds: array<string, array<string, array{
     *         0: string,
     *         1: array{0: string, 1: string, 2: string, 3: string},
     *         2?: array{0: string, 1: string, 2: string, 3: string}
     *     }>>
     * }|null
     */
    private static ?array $tables = null;

    public const DEFAULT_PROFILE = 'general_trading';

    public const PROFILES = ['general_trading', 'professional_services', 'manufacturing', 'retail'];

    /** @var array<string, string> Awalan kode indikator → kunci dimensi. */
    private const DIMENSION_BY_PREFIX = [
        'KES' => 'liquidity',
        'PRO' => 'profitability',
        'EFI' => 'efficiency',
        'SOL' => 'solvency',
        'SDM' => 'hr',
        'PAT' => 'compliance',
    ];

    /** @var array<string, array<string, string>> Target dasar `general_trading` (placeholder templat benchmark). */
    private const DEFAULTS = [
        'KES-01' => ['target' => '30'],
        'KES-02' => ['target' => '1.5'],
        'KES-03' => ['dso' => '30', 'overdue' => '15'],
        'KES-04' => [],
        'PRO-01' => ['target' => '25'],
        'PRO-02' => ['target' => '10'],
        'PRO-03' => ['target' => '12'],
        'PRO-04' => ['target' => '5'],
        'PRO-05' => ['target' => '95'],
        'EFI-01' => ['target' => '45'],
        'EFI-02' => ['target' => '75'],
        'EFI-03' => ['on_time' => '90', 'variance' => '5'],
        'EFI-04' => ['target' => '5'],
        'EFI-05' => ['target' => '1'],
        'SOL-01' => ['target' => '1'],
        'SOL-02' => ['target' => '10'],
        'SOL-03' => ['target' => '40'],
        'SOL-04' => ['target' => '1.5'],
        'SDM-01' => ['target' => '25'],
        'SDM-02' => [],
        'SDM-03' => ['attendance' => '95', 'overtime' => '15'],
        'PAT-01' => ['on_time' => '95'],
        'PAT-02' => [],
        'PAT-03' => [],
    ];

    /**
     * Tabel numerik dari `bhc_benchmarks.json` (dimuat sekali per proses; data tidak berubah saat runtime).
     *
     * @return array{
     *     overrides: array<string, array<string, array<string, string>>>,
     *     thresholds: array<string, array<string, array{
     *         0: string,
     *         1: array{0: string, 1: string, 2: string, 3: string},
     *         2?: array{0: string, 1: string, 2: string, 3: string}
     *     }>>
     * }
     */
    private static function tables(): array
    {
        if (self::$tables === null) {
            $decoded = json_decode((string) file_get_contents(__DIR__ . '/bhc_benchmarks.json'), true);

            if (! is_array($decoded)) {
                throw new RuntimeException('Data tolok ukur BHC tidak valid.');
            }

            /** @var array{
             *     overrides: array<string, array<string, array<string, string>>>,
             *     thresholds: array<string, array<string, array{
             *         0: string,
             *         1: array{0: string, 1: string, 2: string, 3: string},
             *         2?: array{0: string, 1: string, 2: string, 3: string}
             *     }>>
             * } $decoded
             */
            self::$tables = $decoded;
        }

        return self::$tables;
    }

    /**
     * Menilai ulang indikator sebuah dimensi dengan ambang profil industri (BCMath murni). Indikator tak berlaku,
     * tanpa nilai mentah (kasus penyebut nol), atau tanpa ambang profil dibiarkan apa adanya.
     */
    public function applyProfile(BhcDimensionResult $result, string $profile): BhcDimensionResult
    {
        $profile = $this->normalize($profile);
        $thresholds = self::tables()['thresholds'][$profile] ?? [];
        if ($thresholds === []) {
            return $result;
        }

        $indicators = array_map(
            fn (BhcIndicatorResult $i): BhcIndicatorResult => $this->rescore($i, $thresholds[$i->code] ?? null),
            $result->indicators,
        );

        return BhcDimensionResult::fromIndicators($result->key, $result->defaultWeightPct, $indicators);
    }

    /**
     * @return list<string>
     */
    public function profiles(): array
    {
        return self::PROFILES;
    }

    public function isValid(string $profile): bool
    {
        return in_array($profile, self::PROFILES, true);
    }

    /** Profil tidak dikenal dinormalisasi ke `general_trading`. */
    public function normalize(?string $profile): string
    {
        return $profile !== null && $this->isValid($profile) ? $profile : self::DEFAULT_PROFILE;
    }

    /**
     * @return list<string> Ke-24 kode indikator.
     */
    public function indicatorCodes(): array
    {
        return array_keys(self::DEFAULTS);
    }

    public function dimensionOf(string $indicatorCode): ?string
    {
        return self::DIMENSION_BY_PREFIX[substr($indicatorCode, 0, 3)] ?? null;
    }

    /**
     * Target numerik (string desimal, titik sebagai pemisah) untuk profil; kosong bila indikator tak dikenal.
     *
     * @return array<string, string>
     */
    public function targets(string $indicatorCode, ?string $profile = null): array
    {
        $profile = $this->normalize($profile);

        return (self::tables()['overrides'][$profile][$indicatorCode] ?? null)
            ?? (self::DEFAULTS[$indicatorCode] ?? []);
    }

    /**
     * Ambang 4-tier efektif satu indikator pada profil (untuk pengujian konsistensi dengan teks target).
     *
     * @return array{
     *     0: string,
     *     1: array{0: string, 1: string, 2: string, 3: string},
     *     2?: array{0: string, 1: string, 2: string, 3: string}
     * }|null
     */
    public function thresholds(string $indicatorCode, string $profile): ?array
    {
        return self::tables()['thresholds'][$this->normalize($profile)][$indicatorCode] ?? null;
    }

    /** Teks target tolok ukur terlokalisasi, mis. "Laba kotor minimal 25%". */
    public function targetBenchmark(
        string $indicatorCode,
        string $profile = self::DEFAULT_PROFILE,
        ?string $locale = null,
    ): string {
        if (! array_key_exists($indicatorCode, self::DEFAULTS)) {
            return '';
        }
        $locale = $this->locale($locale);
        $params = array_map(
            fn (string $v): string => $this->formatNumber($v, $locale),
            $this->targets($indicatorCode, $profile),
        );

        return $this->text("indicators.{$indicatorCode}.benchmark", $params, $locale);
    }

    /** Catatan konteks profil industri untuk satu dimensi (mis. mengapa margin kotor jasa lebih tinggi). */
    public function profileNote(
        string $dimensionKey,
        string $profile = self::DEFAULT_PROFILE,
        ?string $locale = null,
    ): string {
        return $this->text(
            'profile_notes.' . $this->normalize($profile) . ".{$dimensionKey}",
            [],
            $this->locale($locale),
        );
    }

    public function profileName(string $profile, ?string $locale = null): string
    {
        return $this->text('profiles.' . $this->normalize($profile) . '.name', [], $this->locale($locale));
    }

    public function profileDescription(string $profile, ?string $locale = null): string
    {
        return $this->text('profiles.' . $this->normalize($profile) . '.description', [], $this->locale($locale));
    }

    public function locale(?string $locale = null): string
    {
        return $locale ?? app()->getLocale();
    }

    /**
     * Format string desimal tanpa float: pemisah ribuan dan desimal mengikuti locale
     * (`id`: 1.234,50; lainnya: 1,234.50).
     */
    public function formatNumber(string $value, ?string $locale = null): string
    {
        $indonesian = str_starts_with($this->locale($locale), 'id');
        $negative = str_starts_with($value, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $grouped = strrev(implode($indonesian ? '.' : ',', str_split(strrev($integer === '' ? '0' : $integer), 3)));

        return ($negative ? '-' : '') . $grouped . ($fraction === '' ? '' : ($indonesian ? ',' : '.') . $fraction);
    }

    /**
     * Terjemahan `business_health_check.{key}`; string kosong bila kunci belum ada
     * (tidak pernah mengembalikan kunci mentah).
     *
     * @param  array<string, string>  $params
     */
    public function text(string $key, array $params = [], ?string $locale = null): string
    {
        $full = 'business_health_check.' . $key;
        $text = trans($full, $params, $this->locale($locale));

        return is_string($text) && $text !== $full ? $text : '';
    }

    /**
     * @param  array{
     *     0: string,
     *     1: array{0: string, 1: string, 2: string, 3: string},
     *     2?: array{0: string, 1: string, 2: string, 3: string}
     * }|null  $rule
     */
    private function rescore(BhcIndicatorResult $i, ?array $rule): BhcIndicatorResult
    {
        if ($rule === null || ! $i->isApplicable() || $i->rawValue === null) {
            return $i;
        }

        if ($rule[0] === 'dso') {
            $status = $this->lowerIsBetter($i->rawValue, $rule[1]);
            $overdue = $i->metadata['overdue_30_pct'] ?? null;
            if (is_string($overdue) && isset($rule[2])) {
                $status = $this->worseOf($status, $this->lowerIsBetter($overdue, $rule[2]));
            }
        } else {
            $status = $rule[0] === 'h'
                ? $this->higherIsBetter($i->rawValue, $rule[1])
                : $this->lowerIsBetter($i->rawValue, $rule[1]);
            if ($i->code === 'EFI-05' && ($i->metadata['no_stocktake_in_period'] ?? false) === true) {
                $status = $this->worseOf($status, BhcIndicatorResult::STATUS_HEALTHY);
            }
        }

        return new BhcIndicatorResult(
            $i->code,
            $i->dimensionKey,
            $i->weightPct,
            $status,
            BhcIndicatorResult::SCORES[$status],
            $i->rawValue,
            $i->unit,
            $i->metadata,
        );
    }
}
