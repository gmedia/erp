<?php

namespace App\Services\Projects;

use App\Exceptions\ApiErrorException;
use App\Models\Project;
use App\Models\ProjectRevenueRecognition;
use Illuminate\Support\Facades\DB;

/**
 * Posisi kontrak proyek PSAK 72 (T4C-PR3b, #1113). BCMath murni atas string desimal.
 *
 * Posisi kontrak = pendapatan kumulatif yang sudah diakui - penagihan kumulatif (sebelum PPN):
 * positif = aset kontrak (Unbilled Revenue 11410), negatif = liabilitas kontrak (Deferred Revenue 21310).
 * Penagihan kumulatif dihitung dari baris timesheet/milestone yang tertaut faktur pelanggan yang SUDAH
 * mengikat GL (bukan `draft`/`cancelled`/`void`): faktur draft belum memposting Cr 21310/11410, sehingga
 * tidak boleh dikuras pengakuan pendapatan. Alokasi penagihan baru memakai `$includeDrafts = true` agar
 * dua draft berurutan tidak mengalokasikan saldo aset kontrak yang sama dua kali.
 */
class ProjectContractPositionService
{
    private const SCALE = 2;

    /** @var list<string> */
    private const INACTIVE_INVOICE_STATUSES = ['cancelled', 'void'];

    private const BASE_CURRENCY = 'IDR';

    /**
     * Penagihan kumulatif proyek (DPP, tanpa PPN) dari jam kerja dan milestone yang sudah ditagih.
     */
    public function cumulativeBilled(int $projectId, bool $includeDrafts = false): string
    {
        $excluded = $includeDrafts ? self::INACTIVE_INVOICE_STATUSES : [...self::INACTIVE_INVOICE_STATUSES, 'draft'];

        $timesheet = (string) DB::table('project_timesheet_entries')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'project_timesheet_entries.customer_invoice_id')
            ->where('project_timesheet_entries.project_id', $projectId)
            ->whereNotIn('customer_invoices.status', $excluded)
            ->sum('project_timesheet_entries.billable_amount');

        $milestones = (string) DB::table('project_milestones')
            ->join('customer_invoices', 'customer_invoices.id', '=', 'project_milestones.customer_invoice_id')
            ->where('project_milestones.project_id', $projectId)
            ->whereNotIn('customer_invoices.status', $excluded)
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
    public function balances(int $projectId, bool $includeDrafts = false): array
    {
        $position = bcsub($this->cumulativeRecognized($projectId), $this->cumulativeBilled($projectId, $includeDrafts), self::SCALE);

        return [
            'unbilled' => bccomp($position, '0', self::SCALE) > 0 ? $position : '0.00',
            'deferred' => bccomp($position, '0', self::SCALE) < 0 ? bcmul($position, '-1', self::SCALE) : '0.00',
        ];
    }

    /**
     * Apakah proyek masih punya faktur penagihan `draft` (belum diposting ke GL).
     */
    public function hasDraftInvoices(int $projectId): bool
    {
        $draftIds = fn (string $table) => DB::table($table)
            ->join('customer_invoices', 'customer_invoices.id', '=', $table . '.customer_invoice_id')
            ->where($table . '.project_id', $projectId)
            ->where('customer_invoices.status', 'draft');

        return $draftIds('project_timesheet_entries')->exists() || $draftIds('project_milestones')->exists();
    }

    /**
     * Fail closed: penagihan dan pengakuan hanya mendukung mata uang dasar (IDR). Proyek valuta asing ditolak
     * agar nilai kontrak tidak diposting diam-diam sebagai IDR.
     */
    public function assertBaseCurrency(Project $project): void
    {
        if ($project->currency_id === null) {
            return;
        }

        $code = (string) $project->currency()->value('code');

        if (strtoupper($code) !== self::BASE_CURRENCY) {
            throw ApiErrorException::translated(422, 'projects.currency_not_supported', 'projects.currency_not_supported');
        }
    }
}
