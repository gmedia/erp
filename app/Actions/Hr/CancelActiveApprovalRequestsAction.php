<?php

namespace App\Actions\Hr;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use Illuminate\Database\Eloquent\Model;

/**
 * Membatalkan ApprovalRequest aktif (pending/in_progress) milik sebuah dokumen approvable.
 *
 * Step `pending` diubah menjadi `skipped` agar tidak dapat diaktifkan kembali, dan request menjadi
 * `cancelled` agar listener mirror tidak membangkitkan status dokumen yang sudah batal.
 * Wajib dipanggil di dalam transaksi DB milik pemanggil.
 */
class CancelActiveApprovalRequestsAction
{
    private const ACTIVE_STATUSES = ['pending', 'in_progress'];

    public function execute(Model $approvable): void
    {
        $requests = ApprovalRequest::query()
            ->where('approvable_type', $approvable::class)
            ->where('approvable_id', $approvable->getKey())
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->get();

        foreach ($requests as $request) {
            ApprovalRequestStep::query()
                ->where('approval_request_id', $request->getKey())
                ->where('status', 'pending')
                ->update(['status' => 'skipped']);

            $request->update(['status' => 'cancelled', 'completed_at' => now()]);
        }
    }
}
