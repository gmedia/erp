<?php

use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\BusinessHealthCheck;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Models\User;
use App\Services\BusinessHealthCheck\BhcMetricContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('business-health-check');

/**
 * @return array{a: Company, b: Company, b1: Branch, b2: Branch, fy: FiscalYear, acc: array<string, Account>}
 */
function bhcWorld(): array
{
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $b1 = Branch::factory()->create(['company_id' => $a->id]);
    $b2 = Branch::factory()->create(['company_id' => $a->id]);
    $fy = FiscalYear::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fy->id, 'status' => 'active']);

    $make = fn (string $code, string $type, string $normal, ?string $sub = null, bool $cash = false): Account => Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal,
        'sub_type' => $sub, 'is_cash_flow' => $cash, 'is_active' => true,
    ]);

    return ['a' => $a, 'b' => $b, 'b1' => $b1, 'b2' => $b2, 'fy' => $fy, 'acc' => [
        'cash' => $make('11110', 'asset', 'debit', 'current_asset', true),
        'fixed' => $make('12000', 'asset', 'debit', 'non_current_asset'),
        'liab' => $make('21000', 'liability', 'credit', 'current_liability'),
        'equity' => $make('31000', 'equity', 'credit'),
        'rev' => $make('41000', 'revenue', 'credit'),
        'cogs' => $make('51000', 'expense', 'debit'),
        'salary' => $make('52100', 'expense', 'debit'),
        'dep' => $make('53000', 'expense', 'debit'),
    ]];
}

function bhcJournal(array $w, Company $company, ?Branch $branch, string $date, Account $debit, Account $credit, string $amount, string $status = 'posted'): void
{
    static $n = 0;
    $id = DB::table('journal_entries')->insertGetId([
        'company_id' => $company->id, 'branch_id' => $branch?->id, 'fiscal_year_id' => $w['fy']->id,
        'entry_number' => 'JV-BHC-' . (++$n), 'entry_date' => $date, 'description' => 'Jurnal umum',
        'status' => $status, 'journal_type' => 'general', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('journal_entry_lines')->insert([
        ['journal_entry_id' => $id, 'account_id' => $debit->id, 'branch_id' => $branch?->id, 'debit' => $amount, 'credit' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['journal_entry_id' => $id, 'account_id' => $credit->id, 'branch_id' => $branch?->id, 'debit' => 0, 'credit' => $amount, 'created_at' => now(), 'updated_at' => now()],
    ]);
}

function bhcSeedLedger(array $w): void
{
    ['a' => $a, 'b' => $b, 'b1' => $b1, 'b2' => $b2, 'acc' => $c] = $w;
    bhcJournal($w, $a, $b1, '2026-01-15', $c['cash'], $c['equity'], '10000.00');
    bhcJournal($w, $a, $b1, '2026-02-10', $c['cash'], $c['rev'], '2000.00');
    bhcJournal($w, $a, $b1, '2026-02-12', $c['cogs'], $c['cash'], '800.00');
    bhcJournal($w, $a, $b1, '2026-03-05', $c['cash'], $c['rev'], '5000.00');
    bhcJournal($w, $a, $b1, '2026-03-08', $c['cogs'], $c['cash'], '2000.00');
    bhcJournal($w, $a, $b1, '2026-03-09', $c['salary'], $c['cash'], '600.00');
    bhcJournal($w, $a, $b1, '2026-03-10', $c['fixed'], $c['liab'], '3000.00');
    bhcJournal($w, $a, $b1, '2026-03-20', $c['dep'], $c['liab'], '100.00');
    bhcJournal($w, $a, $b1, '2026-03-21', $c['cash'], $c['rev'], '99999.00', 'draft');
    bhcJournal($w, $a, $b2, '2026-03-15', $c['cash'], $c['rev'], '700.00');
    bhcJournal($w, $b, null, '2026-03-15', $c['cash'], $c['rev'], '55555.00');
}

function bhcBuild(array $w, ?Branch $branch): BhcMetricSnapshot
{
    return app(BhcMetricContext::class)->build($w['a']->id, $branch?->id, '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28');
}

it('memberi ULID sebagai route key BusinessHealthCheck', function (): void {
    $w = bhcWorld();
    $user = User::factory()->create();
    $check = BusinessHealthCheck::create([
        'company_id' => $w['a']->id, 'fiscal_year_id' => $w['fy']->id, 'title' => 'Diagnosis Kuartal I',
        'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'overall_score' => '72.50',
        'health_grade' => BusinessHealthCheck::GRADE_HEALTHY, 'data_completeness_pct' => '100.00',
        'narrative_source' => BusinessHealthCheck::NARRATIVE_DETERMINISTIC,
        'executive_summary' => [], 'dimensions_payload' => [], 'priority_recommendations' => [],
        'generated_by' => $user->id, 'generated_at' => now(),
    ]);

    expect($check->getRouteKeyName())->toBe('ulid')
        ->and(Str::isUlid($check->ulid))->toBeTrue()
        ->and($check->fresh()->overall_score)->toBe('72.50')
        ->and($check->fresh()->industry_benchmark_profile)->toBe('general_trading')
        ->and($check->generator->is($user))->toBeTrue();
});

it('menghitung metrik cabang dengan BCMath dan mengabaikan jurnal draft serta cabang/perusahaan lain', function (): void {
    $w = bhcWorld();
    bhcSeedLedger($w);

    DB::enableQueryLog();
    $s = bhcBuild($w, $w['b1']);
    $ledgerQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'journal_entry_lines'));
    DB::disableQueryLog();

    expect($ledgerQueries)->toHaveCount(1)
        ->and($s->cash)->toBe('13600.00')
        ->and($s->currentAssets)->toBe('13600.00')
        ->and($s->totalAssets)->toBe('16600.00')
        ->and($s->averageTotalAssets)->toBe('13900.00')
        ->and($s->currentLiabilities)->toBe('3100.00')
        ->and($s->equity)->toBeNull()
        ->and($s->revenue)->toBe('5000.00')
        ->and($s->cogs)->toBe('2000.00')
        ->and($s->grossProfit())->toBe('3000.00')
        ->and($s->payrollExpense)->toBe('600.00')
        ->and($s->depreciationExpense)->toBe('100.00')
        ->and($s->netIncome)->toBe('2300.00')
        ->and($s->netCashFlow())->toBe('2400.00')
        ->and($s->comparisonRevenue)->toBe('2000.00')
        ->and($s->comparisonNetIncome)->toBe('1200.00')
        ->and($s->comparisonNetCashFlow)->toBe('1200.00')
        ->and($s->cashOutflow90Days)->toBe('3400.00')
        ->and($s->averageDailyCashOutflow)->toBe('37.77');
});

it('mengagregasi seluruh cabang perusahaan saat branch null dan menghitung ekuitas', function (): void {
    $w = bhcWorld();
    bhcSeedLedger($w);

    $s = bhcBuild($w, null);

    expect($s->isConsolidated())->toBeTrue()
        ->and($s->cash)->toBe('14300.00')
        ->and($s->revenue)->toBe('5700.00')
        ->and($s->totalLiabilities)->toBe('3100.00')
        ->and($s->equity)->toBe('14200.00')
        ->and(bcadd($s->totalLiabilities, $s->equity, 2))->toBe($s->totalAssets);
});

it('mengisolasi data perusahaan lain pada subledger, SDM, penutupan, dan rekonsiliasi', function (): void {
    $w = bhcWorld();
    $user = User::factory()->create();
    bhcSeedLedger($w);

    $invoice = fn (Company $c, Branch $b, string $status, string $due, string $due_amount): CustomerInvoice => CustomerInvoice::factory()->create([
        'company_id' => $c->id, 'branch_id' => $b->id, 'status' => $status, 'invoice_date' => '2026-02-01',
        'due_date' => $due, 'amount_due' => $due_amount, 'exchange_rate' => '1.000000',
    ]);
    $invoice($w['a'], $w['b1'], 'sent', '2026-02-10', '1000.00');
    $invoice($w['a'], $w['b1'], 'overdue', '2026-03-25', '500.00');
    $invoice($w['a'], $w['b1'], 'draft', '2026-02-10', '9000.00');
    $invoice($w['a'], $w['b2'], 'sent', '2026-02-10', '300.00');
    $otherBranch = Branch::factory()->create(['company_id' => $w['b']->id]);
    $invoice($w['b'], $otherBranch, 'sent', '2026-02-10', '7777.00');

    foreach ([[$w['a'], $w['b1']], [$w['a'], $w['b1']], [$w['a'], $w['b2']], [$w['b'], $otherBranch]] as [$company, $branch]) {
        Employment::factory()->create([
            'employee_id' => Employee::factory()->create()->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);
    }

    PeriodClosing::factory()->create([
        'company_id' => $w['a']->id, 'fiscal_year_id' => $w['fy']->id, 'period_month' => 2, 'period_year' => 2026,
        'closing_type' => 'monthly', 'status' => 'closed', 'retained_earnings_account_id' => $w['acc']['equity']->id,
        'created_by' => $user->id,
    ]);
    BankReconciliation::factory()->create([
        'account_id' => $w['acc']['cash']->id, 'branch_id' => $w['b1']->id, 'fiscal_year_id' => $w['fy']->id,
        'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'status' => 'completed', 'difference' => '0.00',
    ]);

    $branch = bhcBuild($w, $w['b1']);
    $all = bhcBuild($w, null);

    expect($branch->receivablesTotal)->toBe('1500.00')
        ->and($branch->receivablesOverdue30)->toBe('1000.00')
        ->and($all->receivablesTotal)->toBe('1800.00')
        ->and($branch->activeEmployees)->toBe(2)
        ->and($all->activeEmployees)->toBe(3)
        ->and($all->previousMonthClosed)->toBeTrue()
        ->and($branch->cashAccountsTotal)->toBe(1)
        ->and($branch->cashAccountsReconciled)->toBe(1)
        ->and(bhcBuild($w, $w['b2'])->cashAccountsReconciled)->toBe(0);
});

it('mengembalikan nol aman untuk buku besar kosong', function (): void {
    $w = bhcWorld();

    $s = bhcBuild($w, null);

    expect($s->hasLedgerData)->toBeFalse()
        ->and($s->cash)->toBe('0.00')
        ->and($s->revenue)->toBe('0.00')
        ->and($s->netIncome)->toBe('0.00')
        ->and($s->equity)->toBe('0.00')
        ->and($s->averageDailyCashOutflow)->toBe('0.00')
        ->and($s->receivablesTotal)->toBe('0.00')
        ->and($s->previousMonthClosed)->toBeFalse();
});
