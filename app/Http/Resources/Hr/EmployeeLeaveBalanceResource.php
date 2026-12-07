<?php

namespace App\Http\Resources\Hr;

use App\Models\EmployeeLeaveBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Saldo cuti karyawan (T3A-PR3a, #1046). `available_days` = entitled + carried_over - used - pending.
 *
 * @property EmployeeLeaveBalance $resource
 *
 * @mixin EmployeeLeaveBalance
 */
class EmployeeLeaveBalanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $balance = $this->resource;

        $total = bcadd((string) $balance->entitled_days, (string) $balance->carried_over_days, 2);
        $consumed = bcadd((string) $balance->used_days, (string) $balance->pending_days, 2);

        return [
            'id' => $balance->id,
            'ulid' => $balance->ulid,
            'employee_id' => $balance->employee_id,
            'employee' => $balance->employee?->only(['id', 'name']),
            'leave_type_id' => $balance->leave_type_id,
            'leave_type' => $balance->leaveType?->only(['id', 'ulid', 'code', 'name']),
            'year' => $balance->year,
            'entitled_days' => $balance->entitled_days,
            'carried_over_days' => $balance->carried_over_days,
            'used_days' => $balance->used_days,
            'pending_days' => $balance->pending_days,
            'available_days' => bcsub($total, $consumed, 2),
            'created_at' => $balance->created_at?->toIso8601String(),
            'updated_at' => $balance->updated_at?->toIso8601String(),
        ];
    }
}
