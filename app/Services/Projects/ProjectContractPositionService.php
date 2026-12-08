<?php

namespace App\Services\Projects;

use App\Models\ProjectRevenueRecognition;
use Illuminate\Support\Facades\DB;

/**
 * Posisi kontrak proyek PSAK 72 (T4C-PR3b, #1113). BCMath murni atas string desimal.
 *
 * Posisi kontrak = pendapatan kumulatif yang sudah diakui - penagihan kumulatif (sebelum PPN):
 * positif = aset kontrak (Unbilled Revenue 11410), negatif = liabilitas kontrak (Deferred Revenue 21310).
 * Penagihan kumulatif dihitung dari baris timesheet/milestone yang tertaut faktur pelanggan aktif
 * (bukan `cancelled`/`void`), sehingga tidak butuh kolom proyek pada faktur.
 */
class ProjectContractPositionService
{
    private const SCALE = 2;

    /** @var list<string> */
    private const INACTIVE_INVOICE_STATUSES = ['cancelled', 'void'];

    /**
     * Penagihan kumulatif proyek (DPP, tanpa PPN) dari jam kerja dan milestone yang sudah ditagih.
     */
    public function cumulativeBilled(int $projectId): string
    {
        $timesheet = (string) DB::table('project_timesheet_entries')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'project_timesheet_entries.customer_invoice_id')
            ->where('project_timesheet_entries.project_id', $projectId)
            ->whereNotIn('customer_invoices.status', self::INACTIVE_INVOICE_STATUSES)
            ->sum('project_timesheet_entries.billable_amount');

        $milestones = (string) DB::table('project_milestones')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'project_milestones.customer_invoice_id')
            ->where('project_milestones.project_id', $projectId)
            ->whereNotIn('customer_invoices.status', self::INACTIVE_INVOICE_STATUSES)
            ->sum('project_milestones.amount');

        return bcadd(bcadd($timesheet, '0', self::SCALE), bcadd($milestones, '0', self::SCALE), self::SCALE);
    }

    /**
     * Pengakuan posted terakhir (periode terbaru) milik proyek, atau null bila belum pernah diakui.
     */
    public function latestRecognition(int $projectId): ?ProjectRevenueRecognition
    {
        return ProjectRevenueRecognition::query()
            ->where('project_id', $projectId)
            ->where('status', ProjectRevenueRecognition::STATUS_POSTED)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->first();
    }

    /**
     * Pendapatan kumulatif yang sudah diakui (0.00 bila belum ada pengakuan).
     */
    public function cumulativeRecognized(int $projectId): string
    {
        $latest = $this->latestRecognition($projectId);

        return $latest !== null ? bcadd((string) $latest->cumulative_recognized_revenue, '0', self::SCALE) : '0.00';
    }

    /**
     * Saldo aset kontrak (11410) dan liabilitas kontrak (21310) saat ini.
     *
     * @return array{unbilled: string, deferred: string}
     */
    public function balances(int $projectId): array
    {
        $position = bcsub($this->cumulativeRecognized($projectId), $this->cumulativeBilled($projectId), self::SCALE);

        return [
            'unbilled' => bccomp($position, '0', self::SCALE) > 0 ? $position : '0.00',
            'deferred' => bccomp($position, '0', self::SCALE) < 0 ? bcmul($position, '-1', self::SCALE) : '0.00',
        ];
    }
}
