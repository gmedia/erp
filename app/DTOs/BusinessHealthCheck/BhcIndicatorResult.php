<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

/**
 * Hasil satu indikator BHC (BHC-PR2, #1203). Kontrak bersama untuk BHC-PR3/PR4: seluruh angka berupa
 * string desimal BCMath (tanpa float); `score` null bila status `not_applicable` (DATA_TIDAK_TERSEDIA).
 */
final readonly class BhcIndicatorResult
{
    public const STATUS_VERY_HEALTHY = 'very_healthy';

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_WATCH = 'watch';

    public const STATUS_CRITICAL = 'critical';

    public const STATUS_NOT_APPLICABLE = 'not_applicable';

    /** Skor tier blueprint §4.2. */
    public const SCORES = [
        self::STATUS_VERY_HEALTHY => '100.00',
        self::STATUS_HEALTHY => '80.00',
        self::STATUS_NEEDS_ATTENTION => '55.00',
        self::STATUS_WATCH => '40.00',
        self::STATUS_CRITICAL => '20.00',
    ];

    /**
     * @param  array<string, string|int|bool|null>  $metadata
     */
    public function __construct(
        public string $code,
        public string $dimensionKey,
        public string $weightPct,
        public string $status,
        public ?string $score,
        public ?string $rawValue,
        public string $unit,
        public array $metadata = [],
    ) {}

    public function isApplicable(): bool
    {
        return $this->status !== self::STATUS_NOT_APPLICABLE;
    }

    /**
     * @return array{code: string, dimension_key: string, weight_pct: string, status: string, score: string|null, raw_value: string|null, unit: string, metadata: array<string, string|int|bool|null>}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'dimension_key' => $this->dimensionKey,
            'weight_pct' => $this->weightPct,
            'status' => $this->status,
            'score' => $this->score,
            'raw_value' => $this->rawValue,
            'unit' => $this->unit,
            'metadata' => $this->metadata,
        ];
    }
}
