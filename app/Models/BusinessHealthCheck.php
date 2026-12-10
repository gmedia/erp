<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Snapshot Business Health Check (BHC-PR1, #1196). `company()` berasal dari `AssignsCompanyId`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $fiscal_year_id
 * @property string $title
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property Carbon|null $comparison_start
 * @property Carbon|null $comparison_end
 * @property numeric $overall_score
 * @property numeric|null $previous_overall_score
 * @property string $health_grade
 * @property numeric $data_completeness_pct
 * @property string $narrative_source
 * @property string|null $llm_model_used
 * @property array<string, mixed> $executive_summary
 * @property array<string, mixed> $dimensions_payload
 * @property array<int, array<string, mixed>> $priority_recommendations
 * @property string $industry_benchmark_profile
 * @property int $generated_by
 * @property Carbon $generated_at
 */
class BusinessHealthCheck extends Model
{
    use AssignsCompanyId;
    use HasPublicUlid;

    public const GRADE_VERY_HEALTHY = 'very_healthy';

    public const GRADE_HEALTHY = 'healthy';

    public const GRADE_FAIR = 'fair';

    public const GRADE_WATCH = 'watch';

    public const GRADE_CRITICAL = 'critical';

    public const NARRATIVE_DETERMINISTIC = 'deterministic';

    public const NARRATIVE_AI_ENRICHED = 'ai_enriched';

    public const NARRATIVE_DETERMINISTIC_FALLBACK = 'deterministic_fallback';

    public const PROFILE_GENERAL_TRADING = 'general_trading';

    public const PROFILE_PROFESSIONAL_SERVICES = 'professional_services';

    public const PROFILE_MANUFACTURING = 'manufacturing';

    public const PROFILE_RETAIL = 'retail';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'fiscal_year_id',
        'title',
        'period_start',
        'period_end',
        'comparison_start',
        'comparison_end',
        'overall_score',
        'previous_overall_score',
        'health_grade',
        'data_completeness_pct',
        'narrative_source',
        'llm_model_used',
        'executive_summary',
        'dimensions_payload',
        'priority_recommendations',
        'industry_benchmark_profile',
        'generated_by',
        'generated_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'overall_score' => 'decimal:2',
        'previous_overall_score' => 'decimal:2',
        'data_completeness_pct' => 'decimal:2',
        'period_start' => 'date',
        'period_end' => 'date',
        'comparison_start' => 'date',
        'comparison_end' => 'date',
        'generated_at' => 'datetime',
        'executive_summary' => 'array',
        'dimensions_payload' => 'array',
        'priority_recommendations' => 'array',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
