<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\OvertimeRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aturan pengali lembur per perusahaan/shift (T6D-PR5, #1395). Pengali disimpan string decimal
 * agar perhitungan BCMath tanpa konversi float.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $work_shift_id
 * @property string $weekday_multiplier
 * @property string $weekend_multiplier
 * @property string $holiday_multiplier
 * @property int $min_minutes
 * @property bool $is_active
 *
 * @method static \Database\Factories\OvertimeRuleFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OvertimeRule extends Model
{
    /** @use HasFactory<OvertimeRuleFactory> */
    use HasFactory;

    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'work_shift_id',
        'weekday_multiplier',
        'weekend_multiplier',
        'holiday_multiplier',
        'min_minutes',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'weekday_multiplier' => 'decimal:4',
        'weekend_multiplier' => 'decimal:4',
        'holiday_multiplier' => 'decimal:4',
        'min_minutes' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<WorkShift, $this>
     */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
