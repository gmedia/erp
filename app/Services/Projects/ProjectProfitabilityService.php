<?php

namespace App\Services\Projects;

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Models\ExpenseClaim;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Profitabilitas proyek (T4C-PR3a, #1105). Seluruh hitungan memakai BCMath murni atas string desimal.
 *
 * Sumber biaya aktual TUNGGAL adalah buku besar: baris jurnal `posted` bertanda `project_id` pada akun
 * beban (debit - kredit). Klaim beban, item tagihan pemasok, jurnal manual, dan serapan tenaga kerja semua
 * meneruskan tag proyek ke baris jurnalnya saat diposting, sehingga subledger dan jurnal TIDAK dihitung
 * ganda. Pembalikan jurnal membawa tag yang sama dan menetralkan nilainya.
 *
 * - actual_labor_cost   : baris jurnal bersumber `ProjectTimesheet` (serapan tenaga kerja, akun 51300).
 * - actual_expense_cost : baris jurnal bertag lainnya (klaim beban, tagihan pemasok, jurnal manual).
 * - pending_expense_cost: komitmen yang belum masuk GL (klaim `approved`, tagihan terkonfirmasi tanpa jurnal);
 *                         informasi saja, tidak termasuk total_actual_cost.
 * - recognized_revenue  : baris jurnal bertag pada akun pendapatan (kredit - debit).
 * - billed_revenue      : jam timesheet yang sudah ditagihkan ke faktur pelanggan (billable_amount).
 */
class ProjectProfitabilityService
{
    private const SCALE = 2;

    private const PERCENT_SCALE = 2;

    /** @var list<string> kolom metrik yang dijumlahkan lintas proyek (gross_margin dan varians diturunkan). */
    private const TOTAL_FIELDS = [
        'contract_value',
        'budget_amount',
        'actual_labor_cost',
        'actual_expense_cost',
        'total_actual_cost',
        'recognized_revenue',
        'billed_revenue',
    ];

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<int, array<string, mixed>> metrik per id proyek
     */
    public function summarize(Collection $projects, ?string $dateFrom, ?string $dateTo): array
    {
        $ids = $projects->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids === []) {
            return [];
        }

        $journal = $this->journalTotals($ids, $dateFrom, $dateTo);
        $pending = $this->pendingExpenseTotals($ids);
        $billed = $this->billedRevenueTotals($ids);

        $result = [];

        foreach ($projects as $project) {
            $result[(int) $project->id] = $this->metrics(
                $project,
                $journal[$project->id] ?? ['labor' => '0.00', 'expense' => '0.00', 'revenue' => '0.00'],
                $pending[$project->id] ?? '0.00',
                $billed[$project->id] ?? '0.00',
            );
        }

        return $result;
    }

    /**
     * Detail satu proyek: metrik ringkas + rincian per tugas WBS.
     *
     * @return array<string, mixed>
     */
    public function detail(Project $project, ?string $dateFrom, ?string $dateTo): array
    {
        $summary = $this->summarize(collect([$project]), $dateFrom, $dateTo)[(int) $project->id];
        $summary['tasks'] = $this->taskBreakdown($project, $dateFrom, $dateTo);

        return $summary;
    }

    /**
     * Total lintas proyek (BCMath murni) dari metrik hasil summarize(): dipakai bersama oleh ringkasan laporan
     * dan tool asisten agar angka keduanya identik. Hanya agregat; tidak ada identitas proyek/pelanggan.
     *
     * @param  iterable<int, array<string, mixed>>  $metrics
     * @return array<string, int|string|null>
     */
    public function totals(iterable $metrics): array
    {
        $sums = array_fill_keys(self::TOTAL_FIELDS, '0.00');
        $count = 0;

        foreach ($metrics as $row) {
            $count++;

            foreach (self::TOTAL_FIELDS as $field) {
                $sums[$field] = bcadd($sums[$field], (string) $row[$field], self::SCALE);
            }
        }

        $margin = bcsub($sums['recognized_revenue'], $sums['total_actual_cost'], self::SCALE);

        return [
            'project_count' => $count,
            ...$sums,
            'gross_margin' => $margin,
            'gross_margin_percent' => $this->percent($margin, $sums['recognized_revenue']),
            'budget_variance' => bcsub($sums['budget_amount'], $sums['total_actual_cost'], self::SCALE),
        ];
    }

    /**
     * @param  array{labor: string, expense: string, revenue: string}  $journal
     * @return array<string, mixed>
     */
    private function metrics(Project $project, array $journal, string $pending, string $billed): array
    {
        $contract = (string) $project->contract_value;
        $budget = (string) $project->budget_amount;
        $totalCost = bcadd($journal['labor'], $journal['expense'], self::SCALE);
        $revenue = $journal['revenue'];
        $margin = bcsub($revenue, $totalCost, self::SCALE);

        return [
            'project_id' => (int) $project->id,
            'ulid' => $project->ulid,
            'project_number' => $project->project_number,
            'name' => $project->name,
            'status' => $project->status,
            'billing_type' => $project->billing_type,
            'branch_id' => $project->branch_id,
            'customer' => $project->customer?->only(['id', 'name']),
            'contract_value' => bcadd($contract, '0', self::SCALE),
            'budget_amount' => bcadd($budget, '0', self::SCALE),
            'actual_labor_cost' => $journal['labor'],
            'actual_expense_cost' => $journal['expense'],
            'total_actual_cost' => $totalCost,
            'pending_expense_cost' => $pending,
            'recognized_revenue' => $revenue,
            'billed_revenue' => $billed,
            'gross_margin' => $margin,
            'gross_margin_percent' => $this->percent($margin, $revenue),
            'budget_variance' => bcsub($budget, $totalCost, self::SCALE),
            'budget_utilization_percent' => $this->percent($totalCost, $budget),
        ];
    }

    /**
     * Total jurnal bertag per proyek, dipisah labor/expense/revenue (nilai BCMath bersih).
     *
     * @param  list<int>  $projectIds
     * @return array<int, array{labor: string, expense: string, revenue: string}>
     */
    private function journalTotals(array $projectIds, ?string $dateFrom, ?string $dateTo): array
    {
        $rows = $this->taggedLines($projectIds, $dateFrom, $dateTo)
            ->groupBy('journal_entry_lines.project_id', 'accounts.type', 'journal_entries.source_type')
            ->selectRaw('journal_entry_lines.project_id as project_id, accounts.type as account_type, journal_entries.source_type as source_type, SUM(journal_entry_lines.debit) as debit_total, SUM(journal_entry_lines.credit) as credit_total')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $projectId = (int) $row->project_id;
            $totals[$projectId] ??= ['labor' => '0.00', 'expense' => '0.00', 'revenue' => '0.00'];
            $debit = (string) $row->debit_total;
            $credit = (string) $row->credit_total;

            if ($row->account_type === 'expense') {
                $key = $row->source_type === ProjectTimesheet::class ? 'labor' : 'expense';
                $totals[$projectId][$key] = bcadd($totals[$projectId][$key], bcsub($debit, $credit, self::SCALE), self::SCALE);
            } elseif ($row->account_type === 'revenue') {
                $totals[$projectId]['revenue'] = bcadd($totals[$projectId]['revenue'], bcsub($credit, $debit, self::SCALE), self::SCALE);
            }
        }

        return $totals;
    }

    /**
     * Rincian per tugas WBS (termasuk baris "tanpa tugas" bertask null) beserta anggaran tugas.
     *
     * @return list<array<string, mixed>>
     */
    private function taskBreakdown(Project $project, ?string $dateFrom, ?string $dateTo): array
    {
        $rows = $this->taggedLines([(int) $project->id], $dateFrom, $dateTo)
            ->where('accounts.type', 'expense')
            ->groupBy('journal_entry_lines.project_task_id', 'journal_entries.source_type')
            ->selectRaw('journal_entry_lines.project_task_id as task_id, journal_entries.source_type as source_type, SUM(journal_entry_lines.debit) as debit_total, SUM(journal_entry_lines.credit) as credit_total')
            ->get();

        $byTask = [];

        foreach ($rows as $row) {
            $key = $row->task_id !== null ? (int) $row->task_id : 0;
            $byTask[$key] ??= ['labor' => '0.00', 'expense' => '0.00'];
            $bucket = $row->source_type === ProjectTimesheet::class ? 'labor' : 'expense';
            $byTask[$key][$bucket] = bcadd($byTask[$key][$bucket], bcsub((string) $row->debit_total, (string) $row->credit_total, self::SCALE), self::SCALE);
        }

        $breakdown = [];

        $tasks = ProjectTask::query()->where('project_id', $project->id)->orderBy('sort_order')->orderBy('id')->get();

        foreach ($tasks as $task) {
            $breakdown[] = $this->taskRow((int) $task->id, $task->ulid, $task->code, $task->name, (string) $task->budget_amount, $byTask[(int) $task->id] ?? null);
            unset($byTask[(int) $task->id]);
        }

        // Biaya bertag tugas yang sudah dihapus (FK null) atau tanpa tugas dikelompokkan sebagai "tanpa tugas".
        $unallocated = ['labor' => '0.00', 'expense' => '0.00'];

        foreach ($byTask as $bucket) {
            $unallocated['labor'] = bcadd($unallocated['labor'], $bucket['labor'], self::SCALE);
            $unallocated['expense'] = bcadd($unallocated['expense'], $bucket['expense'], self::SCALE);
        }

        // Bucket labor dan expense diperiksa terpisah agar nilai +/- yang saling meniadakan tidak tersembunyi.
        if (bccomp($unallocated['labor'], '0', self::SCALE) !== 0 || bccomp($unallocated['expense'], '0', self::SCALE) !== 0) {
            $breakdown[] = $this->taskRow(null, null, null, null, '0.00', $unallocated);
        }

        return $breakdown;
    }

    /**
     * @param  array{labor: string, expense: string}|null  $costs
     * @return array<string, mixed>
     */
    private function taskRow(?int $id, ?string $ulid, ?string $code, ?string $name, string $budget, ?array $costs): array
    {
        $labor = $costs['labor'] ?? '0.00';
        $expense = $costs['expense'] ?? '0.00';
        $total = bcadd($labor, $expense, self::SCALE);

        return [
            'project_task_id' => $id,
            'ulid' => $ulid,
            'code' => $code,
            'name' => $name,
            'budget_amount' => bcadd($budget, '0', self::SCALE),
            'actual_labor_cost' => $labor,
            'actual_expense_cost' => $expense,
            'total_actual_cost' => $total,
            'budget_variance' => bcsub($budget, $total, self::SCALE),
            'budget_utilization_percent' => $this->percent($total, $budget),
        ];
    }

    /**
     * Komitmen yang belum ada di GL: baris klaim `approved` dan item tagihan terkonfirmasi tanpa jurnal.
     *
     * @param  list<int>  $projectIds
     * @return array<int, string>
     */
    private function pendingExpenseTotals(array $projectIds): array
    {
        $totals = [];

        $claims = DB::table('expense_claim_lines')
            ->join('expense_claims', 'expense_claims.id', '=', 'expense_claim_lines.expense_claim_id')
            ->whereIn('expense_claim_lines.project_id', $projectIds)
            ->where('expense_claims.status', ExpenseClaim::STATUS_APPROVED)
            ->whereNull('expense_claims.journal_entry_id')
            ->groupBy('expense_claim_lines.project_id')
            ->selectRaw('expense_claim_lines.project_id as project_id, SUM(expense_claim_lines.base_amount) as total')
            ->get();

        foreach ($claims as $row) {
            $projectId = (int) $row->project_id;
            $totals[$projectId] = bcadd($totals[$projectId] ?? '0.00', (string) $row->total, self::SCALE);
        }

        // Item tagihan dikonversi ke mata uang dasar per baris (line_total * kurs dokumen) dengan BCMath.
        $bills = DB::table('supplier_bill_items')
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->whereIn('supplier_bill_items.project_id', $projectIds)
            ->whereIn('supplier_bills.status', PostSupplierBillJournalAction::POSTABLE_STATUSES)
            ->whereNull('supplier_bills.journal_entry_id')
            ->select(['supplier_bill_items.project_id', 'supplier_bill_items.line_total', 'supplier_bills.exchange_rate'])
            ->get();

        foreach ($bills as $row) {
            $projectId = (int) $row->project_id;
            $base = bcmul((string) $row->line_total, (string) ($row->exchange_rate ?: '1'), self::SCALE);
            $totals[$projectId] = bcadd($totals[$projectId] ?? '0.00', $base, self::SCALE);
        }

        return $totals;
    }

    /**
     * Pendapatan yang sudah ditagihkan: jam timesheet yang tertaut faktur pelanggan (timesheet disetujui).
     *
     * @param  list<int>  $projectIds
     * @return array<int, string>
     */
    private function billedRevenueTotals(array $projectIds): array
    {
        $rows = DB::table('project_timesheet_entries')
            ->join('project_timesheets', 'project_timesheets.id', '=', 'project_timesheet_entries.project_timesheet_id')
            ->whereIn('project_timesheet_entries.project_id', $projectIds)
            ->join('customer_invoices', 'customer_invoices.id', '=', 'project_timesheet_entries.customer_invoice_id')
            ->whereNotIn('customer_invoices.status', ['cancelled', 'void', 'draft'])
            ->where('project_timesheets.status', ProjectTimesheet::STATUS_APPROVED)
            ->groupBy('project_timesheet_entries.project_id')
            ->selectRaw('project_timesheet_entries.project_id as project_id, SUM(project_timesheet_entries.billable_amount) as total')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $totals[(int) $row->project_id] = bcadd((string) $row->total, '0', self::SCALE);
        }

        return $totals;
    }

    /**
     * Dasar query baris jurnal posted bertag proyek (gabung akun + header jurnal).
     *
     * @param  list<int>  $projectIds
     */
    private function taggedLines(array $projectIds, ?string $dateFrom, ?string $dateTo): Builder
    {
        return DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->join('projects', 'projects.id', '=', 'journal_entry_lines.project_id')
            ->leftJoin('branches as project_branches', 'project_branches.id', '=', 'projects.branch_id')
            ->whereIn('journal_entry_lines.project_id', $projectIds)
            ->where('journal_entries.status', 'posted')
            // Isolasi perusahaan: jurnal harus milik perusahaan yang sama dengan proyek (projects.company_id / cabang).
            ->whereRaw('journal_entries.company_id = COALESCE(projects.company_id, project_branches.company_id)')
            ->when($dateFrom !== null, fn (Builder $query) => $query->where('journal_entries.entry_date', '>=', $dateFrom))
            ->when($dateTo !== null, fn (Builder $query) => $query->where('journal_entries.entry_date', '<=', $dateTo));
    }

    /**
     * Persentase numerator/denominator (BCMath); null bila penyebut nol agar tidak membagi nol.
     */
    private function percent(string $numerator, string $denominator): ?string
    {
        if (bccomp($denominator, '0', self::SCALE) === 0) {
            return null;
        }

        return bcdiv(bcmul($numerator, '100', 6), $denominator, self::PERCENT_SCALE);
    }
}
