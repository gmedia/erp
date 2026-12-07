<?php

namespace App\Contracts;

/**
 * Kontrak segregation of duties (SoD) terpusat untuk entitas yang disetujui.
 *
 * Model yang mengimplementasikan kontrak ini wajib menolak persetujuan oleh pengguna
 * yang termasuk dalam daftar terlarang. Ditegakkan di ResolveApprovalStepActorAction,
 * ApproveApprovalRequestAction (defense-in-depth), dan inbox persetujuan tertunda.
 *
 * Model yang TIDAK mengimplementasikan kontrak ini tetap memakai perilaku self-approval
 * dari #858 (pembuat boleh menyetujui langkahnya sendiri).
 */
interface EnforcesApprovalSoD
{
    /**
     * Daftar ID user yang dilarang menyetujui entitas ini (mis. pembuat dokumen).
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array;
}
