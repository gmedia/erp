<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saldo cuti karyawan per jenis dan tahun (T3A-PR3a, #1046).
 *
 * Saldo tersedia = entitled + carried_over - used - pending.
 *
 * @property int $id
 * @property string $ulid
 * @property int $employee_id
 * @property int $leave_type_id
 * @property int $year
 * @property string $entitled_days
 * @property string $carried_over_days
 * @property string $used_days
 * @property string $pending_days
 */
class EmployeeLeaveBalance extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'year',
        'entitled_days',
        'carried_over_days',
        'used_days',
        'pending_days',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'year' => 'integer',
        'entitled_days' => 'decimal:2',
        'carried_over_days' => 'decimal:2',
        'used_days' => 'decimal:2',
        'pending_days' => 'decimal:2',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }
}
