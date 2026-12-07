<?php

namespace App\Actions\Hr;

use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use Illuminate\Database\Eloquent\Model;

/**
 * Membatalkan ApprovalRequest aktif (pending/in_progress) milik sebuah dokumen approvable HR.
 *
 * Pembungkus tipis atas `CancelApprovalRequestsForEntityAction` (satu implementasi atomik bersama) yang
 * menerima model dan memakai morph class agar cocok dengan `TriggerApprovalAction`.
 * Wajib dipanggil di dalam transaksi DB milik pemanggil.
 */
class CancelActiveApprovalRequestsAction
{
    public function __construct(private readonly CancelApprovalRequestsForEntityAction $cancelApprovals) {}

    public function execute(Model $approvable): void
    {
        $this->cancelApprovals->execute($approvable->getMorphClass(), (int) $approvable->getKey());
    }
}
