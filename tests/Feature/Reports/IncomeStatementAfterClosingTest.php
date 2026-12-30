<?php

use App\Actions\FinancialDashboard\GetFinancialDashboardDataAction;
use App\Actions\PeriodClosings\ClosePeriodAction;
use App\Actions\PeriodClosings\ReopenPeriodAction;
use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Services\Accounting\Psak118IncomeStatementBuilder;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('reports');

/**
 * Satu tahun fiskal dengan pendapatan dan beban, lengkap dengan kas dan laba ditahan (#2256).
 *
 * @return array{year: FiscalYear, accounts: array<string, Account>}
 */
function iscYear(string $year, float $revenue, float $expense, ?Department $department = null): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = [];

    foreach ([['11100', 'asset', 'debit'], ['32000', 'equity', 'credit'], ['41000', 'revenue', 'credit'], ['52000', 'expense', 'debit']] as [$code, $type, $normal]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'name' => "Akun {$code}", 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }

    foreach ([['41000', 0, $revenue], ['52000', $expense, 0]] as [$code, $debit, $credit]) {
        $entry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id, 'entry_date' => "{$year}-06-15", 'status' => 'posted', 'journal_type' => 'general',
        ]);

        foreach ([[$code, $debit, $credit, $department?->id], ['11100', $credit, $debit, null]] as [$lineCode, $lineDebit, $lineCredit, $departmentId]) {
            JournalEntryLine::factory()->create([
                'journal_entry_id' => $entry->id, 'account_id' => $accounts[$lineCode]->id, 'branch_id' => null,
                'department_id' => $departmentId, 'debit' => $lineDebit, 'credit' => $lineCredit,
            ]);
        }
    }

    return ['year' => $fiscalYear, 'accounts' => $accounts];
}

/** @param  array{year: FiscalYear, accounts: array<string, Account>}  $fixture */
function iscClose(array $fixture): PeriodClosing
{
    return app(ClosePeriodAction::class)->execute(PeriodClosing::factory()->annual()->create([
        'fiscal_year_id' => $fixture['year']->id,
        'period_year' => (int) $fixture['year']->name,
        'period_month' => null,
        'status' => 'draft',
        'retained_earnings_account_id' => $fixture['accounts']['32000']->id,
    ]));
}

/**
 * Semua laporan laba rugi untuk tahun itu.
 *
 * @return array<string, mixed>
 */
function iscReports(int $yearId): array
{
    $reports = app(FinancialReportService::class);
    $statement = $reports->getIncomeStatement($yearId);

    return [
        'standard' => $statement,
        'without_department' => $reports->getIncomeStatement($yearId, withoutDepartment: true)['totals'],
        'psak118' => app(Psak118IncomeStatementBuilder::class)->build($yearId),
        'by_department' => $reports->getProfitLossByDepartment($yearId),
        'monthly' => $reports->getMonthlyTrends($yearId),
    ];
}

test('laba rugi tidak berubah setelah tahun ditutup, dibuka, dan ditutup ulang', function () {
    $fixture = iscYear('2026', 1000, 400, Department::factory()->create());
    $yearId = $fixture['year']->id;
    $before = iscReports($yearId);

    expect((float) $before['standard']['totals']['net_income'])->toBe(600.0)
        ->and($before['psak118']['totals']['net_profit'])->toBe(600.0)
        ->and((float) $before['by_department']['totals']['net_income']['total'])->toBe(600.0)
        ->and(array_sum(array_column($before['monthly'], 'net_income')))->toBe(600.0);

    $closing = iscClose($fixture);
    expect(JournalEntry::query()->where('journal_type', 'closing')->count())->toBe(1)
        ->and(iscReports($yearId))->toEqual($before);

    app(ReopenPeriodAction::class)->execute($closing);
    expect(iscReports($yearId))->toEqual($before);

    app(ClosePeriodAction::class)->execute($closing->refresh());
    expect(JournalEntry::query()->where('journal_type', 'closing')->count())->toBe(3)
        ->and(iscReports($yearId))->toEqual($before);
});

test('tahun yang sudah ditutup tetap tampil sebagai pembanding', function () {
    $previous = iscYear('2026', 1000, 400);
    $current = iscYear('2027', 1500, 500);
    iscClose($previous);

    $arguments = [$current['year']->id, $previous['year']->id];
    $standard = app(FinancialReportService::class)->getIncomeStatement(...$arguments)['totals'];
    $psak118 = app(Psak118IncomeStatementBuilder::class)->build(...$arguments)['totals'];

    expect((float) $standard['net_income'])->toBe(1000.0)
        ->and((float) $standard['comparison_revenue'])->toBe(1000.0)
        ->and((float) $standard['comparison_expense'])->toBe(400.0)
        ->and((float) $standard['comparison_net_income'])->toBe(600.0)
        ->and($psak118['comparison_operating_profit'])->toBe(600.0)
        ->and($psak118['comparison_net_profit'])->toBe(600.0);
});

test('dasbor menampilkan laba tahun yang sudah ditutup di kartu, pembanding, dan tren', function () {
    $previous = iscYear('2026', 1000, 400);
    $current = iscYear('2027', 1500, 500);
    iscClose($previous);
    iscClose($current);

    $dashboard = app(GetFinancialDashboardDataAction::class)->execute($current['year']->id, $previous['year']->id);

    expect((float) $dashboard['kpis']['net_income']['value'])->toBe(1000.0)
        ->and((float) $dashboard['kpis']['net_income']['comparison_value'])->toBe(600.0)
        ->and(array_sum(array_column($dashboard['monthly_trends'], 'net_income')))->toBe(1000.0);
});

test('neraca dan neraca saldo tetap menghitung jurnal penutup', function () {
    $fixture = iscYear('2026', 1000, 400);
    $yearId = $fixture['year']->id;
    iscClose($fixture);

    $reports = app(FinancialReportService::class);
    $balanceSheet = $reports->getBalanceSheet($yearId)['totals'];
    $trialBalance = array_column($reports->getTrialBalance($yearId), null, 'code');

    // Laba sudah berada di laba ditahan dan tidak dihitung dua kali sebagai laba berjalan.
    expect((float) $balanceSheet['assets'])->toBe(600.0)
        ->and((float) $balanceSheet['equity'])->toBe(600.0)
        ->and((float) $trialBalance['32000']['credit'])->toBe(600.0)
        ->and((float) $trialBalance['41000']['credit'])->toBe(0.0)
        ->and((float) $trialBalance['52000']['debit'])->toBe(0.0);
});
