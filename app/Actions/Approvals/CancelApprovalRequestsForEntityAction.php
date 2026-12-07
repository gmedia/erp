<?php

namespace App\Actions\Approvals;

use App\Models\ApprovalRequest;

/**
 * Batalkan approval request yang masih berjalan (pending / in_progress) untuk satu entitas (T3B-PR2, #1049).
 *
 * Langkah yang belum diputuskan ditandai `skipped`; request ditandai `cancelled`. Dipakai saat dokumen
 * dibatalkan agar tidak ada persetujuan yatim yang masih menunggu.
 */
class CancelApprovalRequestsForEntityAction
{
    public function execute(string $approvableType, int $approvableId): void
    {
        ApprovalRequest::query()
            ->where('approvable_type', $approvableType)
            ->where('approvable_id', $approvableId)
            ->whereIn('status', ['pending', 'in_progress'])
            ->get()
            ->each(function (ApprovalRequest $request): void {
                $request->steps()->where('status', 'pending')->update(['status' => 'skipped']);
                $request->update(['status' => 'cancelled', 'completed_at' => now()]);
            });
    }
}
