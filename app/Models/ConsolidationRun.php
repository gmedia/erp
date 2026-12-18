<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Satu eksekusi konsolidasi grup (T4D-PR5, #1098). `rate_snapshots` dan `report_snapshot_json`
 * dibekukan saat run dibuat; run historis tidak pernah membaca `exchange_rates` lagi.
 *
 * @property int $id
 * @property string $ulid
 * @property string $run_number
 * @property int $parent_company_id
 * @property int $fiscal_year_id
 * @property Carbon $as_of_date
 * @property int $reporting_currency_id
 * @property string $book_code
 * @property string $status
 * @property array<int, array<string, mixed>> $rate_snapshots
 * @property array<string, mixed>|null $summary_json
 * @property array<string, mixed>|null $report_snapshot_json
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $locked_by
 * @property Carbon|null $locked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $parentCompany
 * @property-read FiscalYear $fiscalYear
 * @property-read Currency $reportingCurrency
 *
 * @mixin \Eloquent
 */
class ConsolidationRun extends Model
{
    use BuildsAttributeCasts, HasPublicUlid, LogsFinancialActivity;

    public const DOCUMENT_TYPE = 'consolidation_run';

    public const DOCUMENT_PREFIX = 'CNS';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_LOCKED = 'locked';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => 'STATUTORY',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'run_number',
        'parent_company_id',
        'fiscal_year_id',
        'as_of_date',
        'reporting_currency_id',
        'book_code',
        'status',
        'rate_snapshots',
        'summary_json',
        'report_snapshot_json',
        'notes',
        'created_by',
        'locked_by',
        'locked_at',
    ];

    public function isLocked(): bool
    {
        return $this->status === self::STATUS_LOCKED;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function parentCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'parent_company_id');
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function reportingCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'reporting_currency_id');
    }

    /**
     * @return HasMany<ConsolidationElimination, $this>
     */
    public function eliminations(): HasMany
    {
        return $this->hasMany(ConsolidationElimination::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['parent_company_id', 'fiscal_year_id', 'reporting_currency_id', 'created_by', 'locked_by']),
            ...$this->dateCasts(['as_of_date']),
            ...$this->datetimeCasts(['locked_at']),
            'rate_snapshots' => 'array',
            'summary_json' => 'array',
            'report_snapshot_json' => 'array',
        ];
    }

    /**
     * Snapshot laporan berukuran besar tidak ikut dicatat ke audit log.
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        return [...self::defaultAuditExcludedAttributes(), 'report_snapshot_json'];
    }
}
