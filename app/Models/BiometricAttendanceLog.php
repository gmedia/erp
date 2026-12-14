<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\BiometricAttendanceLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Log punch mentah dari perangkat biometrik (T6D-PR7, #1397). Tidak menyimpan template biometrik.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $biometric_device_id
 * @property int|null $employee_id
 * @property string $employee_code
 * @property Carbon $punched_at
 * @property string $direction
 * @property string $dedupe_hash
 * @property array<string, mixed>|null $raw_payload
 * @property int|null $attendance_record_id
 * @property Carbon|null $processed_at
 * @property string|null $error_code
 * @property-read BiometricDevice $device
 * @property-read Employee|null $employee
 *
 * @method static \Database\Factories\BiometricAttendanceLogFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class BiometricAttendanceLog extends Model
{
    /** @use HasFactory<BiometricAttendanceLogFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const DIRECTION_UNKNOWN = 'unknown';

    public const ERROR_EMPLOYEE_NOT_FOUND = 'employee_not_found';

    public const ERROR_EMPLOYEE_NO_BRANCH = 'employee_no_branch';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'biometric_device_id',
        'employee_id',
        'employee_code',
        'punched_at',
        'direction',
        'dedupe_hash',
        'raw_payload',
        'attendance_record_id',
        'processed_at',
        'error_code',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'punched_at' => 'datetime',
        'raw_payload' => 'array',
        'processed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<BiometricDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'biometric_device_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
