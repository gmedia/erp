<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Definisi nomor dokumen (period_key = ALL) dan counter per periode (mis. 2026, 2026-12).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property string $document_type
 * @property string $prefix
 * @property string $format_pattern
 * @property string $period_key
 * @property string $reset_policy
 * @property int $padding
 * @property int $last_number
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch|null $branch
 * @property-read Company|null $company
 *
 * @mixin \Eloquent
 */
class DocumentSequence extends Model
{
    use HasPublicUlid;

    public const DEFAULT_COMPANY_ID = 1;

    public const PERIOD_ALL = 'ALL';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'document_type',
        'prefix',
        'format_pattern',
        'period_key',
        'reset_policy',
        'padding',
        'last_number',
        'is_active',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * `period_key` baris counter untuk tanggal ini. Definisi `never` adalah counter-nya sendiri (ALL).
     */
    public function periodKeyFor(CarbonInterface $moment): string
    {
        return match ($this->reset_policy) {
            'yearly' => $moment->format('Y'),
            'monthly' => $moment->format('Y-m'),
            default => self::PERIOD_ALL,
        };
    }

    /**
     * Teks nomor dokumen sesuai `format_pattern`, dengan $sequence di posisi `{SEQ}`.
     */
    public function formatNumber(string $sequence, CarbonInterface $moment, ?int $branchId): string
    {
        return strtr($this->format_pattern, [
            '{PREFIX}' => $this->prefix,
            '{YYYY}' => $moment->format('Y'),
            '{MM}' => $moment->format('m'),
            '{BRANCH}' => (string) ($branchId ?? $this->branch_id ?? ''),
            '{SEQ}' => $sequence,
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'padding' => 'integer',
            'last_number' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
