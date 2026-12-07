<?php

namespace App\Actions\Approvals;

use App\Models\ApprovalRequest;

/**
 * Batalkan approval request yang masih berjalan (pending / in_progress) untuk satu entitas (T3B-PR2, #1049).
 *
 * Langkah yang belum diputuskan ditandai `skipped`; request ditandai `cancelled`. Dipakai saat dokumen
 * dibatalkan agar tidak ada persetujuan yatim yang masih menunggu.
 *
 * Urutan kunci: step pending lebih dulu (sama dengan `ApproveApprovalRequestAction`), lalu request diubah lewat
 * update kondisional atomik sehingga persetujuan final yang terjadi bersamaan tidak pernah tertimpa `cancelled`.
 * Wajib dipanggil di dalam transaksi DB milik pemanggil.
 */
class CancelApprovalRequestsForEntityAction
{
    private const ACTIVE_STATUSES = ['pending', 'in_progress'];

    public function execute(string $approvableType, int $approvableId): void
    {
        ApprovalRequest::query()
            ->where('approvable_type', $approvableType)
            ->where('approvable_id', $approvableId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->get()
            ->each(function (ApprovalRequest $request): void {
                $request->steps()->where('status', 'pending')->update(['status' => 'skipped']);

                ApprovalRequest::query()
                    ->whereKey($request->getKey())
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->update(['status' => 'cancelled', 'completed_at' => now()]);
            });
    }
}
