<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ShiftRotationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Penugasan pola rotasi ke satu karyawan mulai `start_date` (T6D-PR5, #1395).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $shift_pattern_id
 * @property int $employee_id
 * @property Carbon $start_date
 * @property Carbon|null $end_date
 * @property string $status
 *
 * @method static \Database\Factories\ShiftRotationFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ShiftRotation extends Model
{
    /** @use HasFactory<ShiftRotationFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'shift_pattern_id',
        'employee_id',
        'start_date',
        'end_date',
        'status',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /**
     * @return BelongsTo<ShiftPattern, $this>
     */
    public function pattern(): BelongsTo
    {
        return $this->belongsTo(ShiftPattern::class, 'shift_pattern_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
