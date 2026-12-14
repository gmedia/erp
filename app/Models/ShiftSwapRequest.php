<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ShiftSwapRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pengajuan tukar shift (T6D-PR5, #1395). SoD: pemohon tidak boleh menyetujui pengajuannya sendiri.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $requester_employee_id
 * @property int $target_employee_id
 * @property Carbon $work_date
 * @property int $requester_shift_id
 * @property int|null $target_shift_id
 * @property string $status
 * @property string $reason
 * @property int|null $decided_by_user_id
 * @property Carbon|null $decided_at
 *
 * @method static \Database\Factories\ShiftSwapRequestFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ShiftSwapRequest extends Model implements EnforcesApprovalSoD
{
    /** @use HasFactory<ShiftSwapRequestFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'requester_employee_id',
        'target_employee_id',
        'work_date',
        'requester_shift_id',
        'target_shift_id',
        'status',
        'reason',
        'decided_by_user_id',
        'decided_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'work_date' => 'date',
        'decided_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_employee_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'target_employee_id');
    }

    /**
     * SoD (T6D-PR5): akun pemohon dan akun karyawan pemohon tidak boleh menyetujui pengajuan sendiri.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $ids = [];

        $requesterUserId = $this->requester?->user_id;

        if ($requesterUserId !== null) {
            $ids[] = (int) $requesterUserId;
        }

        return array_values(array_unique($ids));
    }
}
