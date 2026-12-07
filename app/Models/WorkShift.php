<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\WorkShiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Shift kerja karyawan. Jam mengikuti format TIME (HH:MM:SS).
 *
 * `is_overnight = true` berarti jam selesai jatuh pada hari berikutnya (mis. 23:00–07:00).
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string $start_time
 * @property string $end_time
 * @property int $break_minutes
 * @property int $late_grace_minutes
 * @property int $early_leave_grace_minutes
 * @property bool $is_overnight
 * @property bool $is_active
 *
 * @method static \Database\Factories\WorkShiftFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class WorkShift extends Model
{
    /** @use HasFactory<WorkShiftFactory> */
    use HasFactory;

    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'start_time',
        'end_time',
        'break_minutes',
        'late_grace_minutes',
        'early_leave_grace_minutes',
        'is_overnight',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'break_minutes' => 'integer',
        'late_grace_minutes' => 'integer',
        'early_leave_grace_minutes' => 'integer',
        'is_overnight' => 'boolean',
        'is_active' => 'boolean',
    ];
}
