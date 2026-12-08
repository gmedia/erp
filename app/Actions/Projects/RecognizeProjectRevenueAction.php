<?php

namespace App\Actions\Projects;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\Project;
use App\Models\ProjectRevenueRecognition;
use App\Services\Projects\ProjectContractPositionService;
use App\Services\Projects\ProjectProfitabilityService;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Pengakuan pendapatan proyek PSAK 72 / IFRS 15 metode cost-to-cost (T4C-PR3b, #1113).
 *
 *   progress   = biaya aktual s.d. tanggal / estimasi total biaya, dijepit 0..1 (4 desimal)
 *   kumulatif  = nilai kontrak x progress
 *   periode    = kumulatif - kumulatif pengakuan sebelumnya (harus > 0)
 *
 * Jurnal (seimbang): saldo liabilitas kontrak 21310 (tagihan melebihi pengakuan) dikuras lebih dulu,
 * sisanya menjadi aset kontrak 11410, lawannya selalu 41300:
 *   Dr 21310 Deferred Revenue (maks. saldo)   Dr 11410 Unbilled Project Revenue (sisa)   Cr 41300 Revenue
 *
 * Faktur penagihan `draft` memblokir pengakuan (422): Dr 21310 atas tagihan yang belum memposting Cr 21310 merusak
 * paritas GL. Proyek `completed` tetap dapat diakui final (`allowClosedProjects`); `cancelled` ditolak lebih dulu.
 *
 * Atomik: proyek dikunci (`lockForUpdate`) di dalam TransactionRetrier, periode tutup diperiksa untuk
 * perusahaan + cabang proyek, dan unik (proyek, tahun, bulan) mencegah pengakuan ganda. BCMath murni.
 */
class RecognizeProjectRevenueAction
{
    private const SCALE = 2;

    private const RATIO_SCALE = 4;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly ProjectProfitabilityService $profitability,
        private readonly ProjectContractPositionService $positions,
    ) {}

    public function execute(Project $project, string $recognitionDate, ?string $estimatedTotalCost, ?string $notes, ?int $createdBy): ProjectRevenueRecognition
    {
        return TransactionRetrier::run(function () use ($project, $recognitionDate, $estimatedTotalCost, $notes, $createdBy): ProjectRevenueRecognition {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            $this->assertRecognizable($locked);
            $this->positions->assertBaseCurrency($locked);

            if ($this->positions->hasDraftInvoices((int) $locked->id)) {
                throw ApiErrorException::translated(422, 'project_revenue.draft_invoice_pending', 'project_revenue.draft_invoice_pending');
            }

            $date = Carbon::parse($recognitionDate);
            $this->assertPeriodOpen($locked, $date);

            $companyId = $locked->resolvedCompanyId();
            $estimate = $estimatedTotalCost ?? (string) $locked->budget_amount;

            if (bccomp($estimate, '0', self::SCALE) <= 0) {
                throw ApiErrorException::translated(422, 'project_revenue.invalid_estimate', 'project_revenue.invalid_estimate');
            }

            $latest = $this->positions->latestRecognition((int) $locked->id);

            if ($latest !== null && ($date->year * 100 + $date->month) <= ($latest->period_year * 100 + $latest->period_month)) {
                throw ApiErrorException::translated(422, 'project_revenue.period_already_recognized', 'project_revenue.period_already_recognized');
            }

            $actualCost = $this->actualCostToDate($locked, $date->toDateString());
            $progress = $this->progress($actualCost, $estimate);
            $cumulative = bcmul((string) $locked->contract_value, $progress, self::SCALE);
            $prior = $latest !== null ? (string) $latest->cumulative_recognized_revenue : '0.00';
            $period = bcsub($cumulative, $prior, self::SCALE);

            if (bccomp($period, '0', self::SCALE) <= 0) {
                throw ApiErrorException::translated(422, 'project_revenue.nothing_to_recognize', 'project_revenue.nothing_to_recognize');
            }

            $balances = $this->positions->balances((int) $locked->id);
            $drain = bccomp($period, $balances['deferred'], self::SCALE) < 0 ? $period : $balances['deferred'];
            $unbilled = bcsub($period, $drain, self::SCALE);

            $recognition = ProjectRevenueRecognition::query()->create([
                'company_id' => $companyId,
                'branch_id' => $locked->branch_id,
                'project_id' => $locked->id,
                'period_year' => $date->year,
                'period_month' => $date->month,
                'recognition_date' => $date->toDateString(),
                'estimated_total_cost' => bcadd($estimate, '0', self::SCALE),
                'actual_cost_to_date' => $actualCost,
                'completion_percentage' => bcmul($progress, '100', self::RATIO_SCALE),
                'cumulative_recognized_revenue' => $cumulative,
                'period_recognized_revenue' => $period,
                'unbilled_revenue_delta' => $unbilled,
                'deferred_revenue_delta' => bcmul($drain, '-1', self::SCALE),
                'status' => ProjectRevenueRecognition::STATUS_DRAFT,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $date->toDateString(),
                'reference' => $locked->project_number . '/' . $date->format('Y-m'),
                'description' => 'Pengakuan pendapatan proyek ' . $locked->project_number . ' periode ' . $date->format('Y-m'),
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => ProjectRevenueRecognition::class,
                'source_id' => $recognition->id,
                'branch_id' => $locked->branch_id,
                'company_id' => $companyId,
                'lines' => $this->journalLines($locked, $date->toDateString(), $period, $drain, $unbilled),
            ], allowClosedProjects: true);

            $recognition->forceFill([
                'journal_entry_id' => $journal->id,
                'status' => ProjectRevenueRecognition::STATUS_POSTED,
            ])->save();

            return $recognition->refresh()->load(['project', 'journalEntry:id,entry_number']);
        }, 'concurrency.conflict');
    }

    private function assertRecognizable(Project $project): void
    {
        if ($project->status === 'cancelled' || $project->billing_type === 'internal') {
            throw ApiErrorException::translated(422, 'project_revenue.not_recognizable', 'project_revenue.not_recognizable');
        }
    }

    private function assertPeriodOpen(Project $project, Carbon $date): void
    {
        $fiscalYearId = FiscalYear::query()
            ->open()
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->value('id');

        if ($fiscalYearId === null) {
            throw ApiErrorException::translated(422, 'projects.fiscal_year_missing', 'projects.fiscal_year_missing');
        }

        $this->periodGuard->execute((int) $fiscalYearId, $date->toDateString(), $project->resolvedCompanyId(), $project->branch_id);
    }

    /**
     * Biaya aktual kumulatif dari buku besar (sumber tunggal profitabilitas), s.d. tanggal pengakuan.
     */
    private function actualCostToDate(Project $project, string $date): string
    {
        $metrics = $this->profitability->summarize(collect([$project]), null, $date)[(int) $project->id];
        $cost = (string) $metrics['total_actual_cost'];

        return bccomp($cost, '0', self::SCALE) < 0 ? '0.00' : bcadd($cost, '0', self::SCALE);
    }

    /**
     * Rasio biaya aktual / estimasi dijepit 0..1 pada 4 desimal.
     */
    private function progress(string $actualCost, string $estimate): string
    {
        $ratio = bcdiv($actualCost, $estimate, self::RATIO_SCALE);

        if (bccomp($ratio, '1', self::RATIO_SCALE) > 0) {
            return '1.0000';
        }

        return bccomp($ratio, '0', self::RATIO_SCALE) < 0 ? '0.0000' : $ratio;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function journalLines(Project $project, string $date, string $period, string $drain, string $unbilled): array
    {
        $coaVersionId = $this->controlAccounts->resolveVersion($date)->id;
        $revenue = $this->controlAccounts->resolveSettingAccount('project_revenue_account_id', '41300', $coaVersionId);
        $memo = 'Pengakuan pendapatan ' . $project->project_number;
        $lines = [];

        if (bccomp($drain, '0', self::SCALE) > 0) {
            $deferred = $this->controlAccounts->resolveSettingAccount('subscription_deferred_revenue_account_id', '21310', $coaVersionId);
            $lines[] = $this->line($project, $deferred->id, $drain, '0.00', $memo, null);
        }

        if (bccomp($unbilled, '0', self::SCALE) > 0) {
            $asset = $this->controlAccounts->resolveSettingAccount('project_unbilled_revenue_account_id', '11410', $coaVersionId);
            $lines[] = $this->line($project, $asset->id, $unbilled, '0.00', $memo, null);
        }

        $lines[] = $this->line(
            $project,
            $revenue->id,
            '0.00',
            $period,
            $memo,
            DepartmentPostingRule::resolve($project->department_id !== null ? (int) $project->department_id : null, $revenue->type),
        );

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function line(Project $project, int $accountId, string $debit, string $credit, string $memo, ?int $departmentId): array
    {
        return [
            'account_id' => $accountId,
            'branch_id' => $project->branch_id,
            'department_id' => $departmentId,
            'project_id' => $project->id,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => $memo,
        ];
    }
}
