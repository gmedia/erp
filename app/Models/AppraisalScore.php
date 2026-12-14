<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nilai per indikator pada satu penilaian (T6D-PR3, #1393). Tidak punya route sendiri;
 * diakses lewat penilaian induknya.
 *
 * @property int $id
 * @property int $employee_appraisal_id
 * @property int $kpi_indicator_id
 * @property string $score
 * @property string $weighted_score
 */
class AppraisalScore extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_appraisal_id',
        'kpi_indicator_id',
        'score',
        'weighted_score',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'score' => 'decimal:2',
        'weighted_score' => 'decimal:2',
    ];

    public function appraisal(): BelongsTo
    {
        return $this->belongsTo(EmployeeAppraisal::class, 'employee_appraisal_id');
    }

    /**
     * @return BelongsTo<KpiIndicator, $this>
     */
    public function indicator(): BelongsTo
    {
        return $this->belongsTo(KpiIndicator::class, 'kpi_indicator_id');
    }
}
