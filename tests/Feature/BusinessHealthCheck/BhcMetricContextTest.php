<?php

use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Asset;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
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
    Company::query()->update(['is_default' => false]);
    $a = Company::factory()->create(['is_default' => true]);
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

function bhcJournal(array $w, Company $company, ?Branch $branch, string $date, Account $debit, Account $credit, string $amount, string $status = 'posted', ?string $reference = null): void
{
    static $n = 0;
    $id = DB::table('journal_entries')->insertGetId([
        'company_id' => $company->id, 'branch_id' => $branch?->id, 'fiscal_year_id' => $w['fy']->id,
        'entry_number' => 'JV-BHC-' . (++$n), 'entry_date' => $date, 'description' => 'Jurnal umum',
        'status' => $status, 'journal_type' => 'general', 'reference' => $reference, 'created_at' => now(), 'updated_at' => now(),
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
    $ledgerQueries = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/from\s+[`"]?journal_entry_lines[`"]?\s+as\s+[`"]?jel/i', $q['query']) === 1);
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
        ->and($s->averageDailyCashOutflow)->toBe('37.78');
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
        'due_date' => $due, 'grand_total' => $due_amount, 'base_grand_total' => $due_amount,
        'amount_due' => $due_amount, 'exchange_rate' => '1.000000',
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

it('memfilter cabang pada baris jurnal (jel.branch_id) untuk jurnal multi-cabang tanpa branch header', function (): void {
    $w = bhcWorld();
    ['a' => $a, 'b1' => $b1, 'b2' => $b2, 'acc' => $c] = $w;
    $id = DB::table('journal_entries')->insertGetId([
        'company_id' => $a->id, 'branch_id' => null, 'fiscal_year_id' => $w['fy']->id,
        'entry_number' => 'JV-BHC-IBC-1', 'entry_date' => '2026-03-15', 'description' => 'Jurnal lintas cabang',
        'status' => 'posted', 'journal_type' => 'general', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $line = fn (Account $acc, ?Branch $br, string $debit, string $credit): array => [
        'journal_entry_id' => $id, 'account_id' => $acc->id, 'branch_id' => $br?->id,
        'debit' => $debit, 'credit' => $credit, 'created_at' => now(), 'updated_at' => now(),
    ];
    DB::table('journal_entry_lines')->insert([
        $line($c['cash'], $b1, '400.00', '0'), $line($c['rev'], $b1, '0', '400.00'),
        $line($c['cash'], $b2, '300.00', '0'), $line($c['rev'], $b2, '0', '300.00'),
    ]);

    $one = bhcBuild($w, $b1);
    $two = bhcBuild($w, $b2);
    $all = bhcBuild($w, null);

    expect($one->cash)->toBe('400.00')
        ->and($one->revenue)->toBe('400.00')
        ->and($two->cash)->toBe('300.00')
        ->and($two->revenue)->toBe('300.00')
        ->and($all->cash)->toBe('700.00')
        ->and($all->revenue)->toBe('700.00');
});

it('tidak menghitung ganda jurnal carry-forward OPENING-FY-% pada saldo neraca dan arus kas', function (): void {
    $w = bhcWorld();
    ['a' => $a, 'b1' => $b1, 'acc' => $c] = $w;
    bhcJournal($w, $a, $b1, '2025-12-31', $c['cash'], $c['equity'], '10000.00');
    bhcJournal($w, $a, $b1, '2026-01-01', $c['cash'], $c['equity'], '10000.00', 'posted', 'OPENING-FY-2026');
    bhcJournal($w, $a, $b1, '2026-01-10', $c['cash'], $c['rev'], '1500.00');

    $s = app(BhcMetricContext::class)->build($a->id, null, '2026-01-01', '2026-01-31');

    expect($s->cash)->toBe('11500.00')
        ->and($s->totalAssets)->toBe('11500.00')
        ->and($s->equity)->toBe('11500.00')
        ->and(bcadd($s->totalLiabilities, $s->equity, 2))->toBe($s->totalAssets)
        ->and($s->openingTotalAssets)->toBe('10000.00')
        ->and($s->cashInflow)->toBe('1500.00')
        ->and($s->revenue)->toBe('1500.00');
});

it('tetap menghitung faktur Maret yang baru dibayar April sebagai piutang terbuka per 2026-03-31', function (): void {
    $w = bhcWorld();
    $invoice = CustomerInvoice::factory()->create([
        'company_id' => $w['a']->id, 'branch_id' => $w['b1']->id, 'status' => 'paid', 'invoice_date' => '2026-03-01',
        'due_date' => '2026-01-20', 'grand_total' => '1000.00', 'base_grand_total' => '1000.00',
        'amount_received' => '1000.00', 'amount_due' => '0.00', 'exchange_rate' => '1.000000',
    ]);
    $receipt = ArReceipt::factory()->create([
        'status' => 'confirmed', 'receipt_date' => '2026-04-05', 'total_amount' => '1000.00',
        'total_allocated' => '1000.00', 'total_unallocated' => '0.00', 'journal_entry_id' => null,
    ]);
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id, 'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '1000.00', 'discount_given' => 0,
    ]);

    $march = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31');
    $april = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-04-01', '2026-04-30');

    expect($march->receivablesTotal)->toBe('1000.00')
        ->and($march->receivablesOverdue30)->toBe('1000.00')
        ->and($april->receivablesTotal)->toBe('0.00');
});

it('membatasi cakupan bank pada akun daun dan menghormati penutupan tahunan', function (): void {
    $w = bhcWorld();
    $parent = Account::factory()->create([
        'coa_version_id' => $w['acc']['cash']->coa_version_id, 'code' => '11100', 'type' => 'asset',
        'normal_balance' => 'debit', 'sub_type' => 'current_asset', 'is_cash_flow' => true, 'is_active' => true,
    ]);
    $w['acc']['cash']->update(['parent_id' => $parent->id]);
    BankReconciliation::factory()->create([
        'account_id' => $parent->id, 'branch_id' => $w['b1']->id, 'fiscal_year_id' => $w['fy']->id,
        'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'status' => 'completed', 'difference' => '0.00',
    ]);
    PeriodClosing::factory()->create([
        'company_id' => $w['a']->id, 'fiscal_year_id' => $w['fy']->id, 'period_month' => 12, 'period_year' => 2026,
        'closing_type' => 'annual', 'status' => 'closed', 'retained_earnings_account_id' => $w['acc']['equity']->id,
        'created_by' => User::factory()->create()->id,
    ]);

    $s = bhcBuild($w, $w['b1']);

    expect($s->cashAccountsTotal)->toBe(1)
        ->and($s->cashAccountsReconciled)->toBe(0)
        ->and($s->previousMonthClosed)->toBeTrue();
});

it('mengagregasi aset tetap in-service per perusahaan/cabang dan target pendapatan Budget aktif', function (): void {
    $w = bhcWorld();
    $other = Branch::factory()->create(['company_id' => $w['b']->id]);
    $asset = fn (Branch $b, string $status, string $cost, string $book): Asset => Asset::factory()->create([
        'branch_id' => $b->id, 'status' => $status, 'purchase_cost' => $cost, 'book_value' => $book,
        'accumulated_depreciation' => bcsub($cost, $book, 2), 'currency' => 'IDR', 'exchange_rate' => '1.000000',
        'base_purchase_cost' => $cost,
    ]);
    $asset($w['b1'], 'active', '1000.00', '600.00');
    $asset($w['b1'], 'maintenance', '500.00', '100.00');
    $asset($w['b1'], 'disposed', '9000.00', '0.00');
    $asset($w['b1'], 'draft', '8000.00', '8000.00');
    $asset($w['b2'], 'active', '200.00', '150.00');
    $asset($other, 'active', '7777.00', '7777.00');

    $revenueAccount = $w['acc']['rev'];
    $line = fn (string $status, string $amount, string $start = '2026-03-01', string $end = '2026-03-31', ?Account $account = null): BudgetLine => BudgetLine::factory()->create([
        'budget_id' => Budget::factory()->create(['fiscal_year_id' => $w['fy']->id, 'status' => $status])->id,
        'account_id' => ($account ?? $revenueAccount)->id, 'period_start' => $start, 'period_end' => $end, 'allocated_amount' => $amount,
    ]);

    expect(bhcBuild($w, null)->budgetRevenueTarget)->toBeNull();

    $line('approved', '4000.00');
    $line('locked', '1000.50');
    $line('draft', '99999.00');
    $line('approved', '88888.00', '2026-05-01', '2026-05-31');
    $line('approved', '77777.00', '2026-03-01', '2026-03-31', $w['acc']['cogs']);

    $company = bhcBuild($w, null);
    $branch = bhcBuild($w, $w['b1']);

    expect($company->fixedAssetsGrossCost)->toBe('1700.00')
        ->and($company->fixedAssetsNetBookValue)->toBe('850.00')
        ->and($branch->fixedAssetsGrossCost)->toBe('1500.00')
        ->and($branch->fixedAssetsNetBookValue)->toBe('700.00')
        ->and($company->budgetRevenueTarget)->toBe('5000.50')
        ->and($branch->budgetRevenueTarget)->toBeNull()
        ->and($company->periodDays())->toBe(31);
});

function bhcCreatorIn(?Company $company): User
{
    $user = User::factory()->create();
    if ($company !== null) {
        $employee = Employee::factory()->create(['user_id' => $user->id]);
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'branch_id' => Branch::factory()->create(['company_id' => $company->id])->id,
            'is_current' => true,
        ]);
    }

    return $user;
}

function bhcBudgetLine(array $w, User $creator, string $amount, string $start = '2026-03-01', string $end = '2026-03-31'): void
{
    BudgetLine::factory()->create([
        'budget_id' => Budget::factory()->create([
            'fiscal_year_id' => $w['fy']->id, 'status' => 'approved', 'created_by' => $creator->id,
        ])->id,
        'account_id' => $w['acc']['rev']->id, 'period_start' => $start, 'period_end' => $end, 'allocated_amount' => $amount,
    ]);
}

it('mengisolasi Budget per perusahaan berdasarkan perusahaan pembuatnya', function (): void {
    $w = bhcWorld();

    bhcBudgetLine($w, bhcCreatorIn($w['a']), '4000.00');
    bhcBudgetLine($w, bhcCreatorIn($w['b']), '700.00');
    bhcBudgetLine($w, bhcCreatorIn(null), '50.00');

    $asCompany = fn (Company $c) => app(BhcMetricContext::class)->build($c->id, null, '2026-03-01', '2026-03-31')->budgetRevenueTarget;

    expect($asCompany($w['a']))->toBe('4050.00')
        ->and($asCompany($w['b']))->toBe('700.00');
});

it('tidak membocorkan Budget perusahaan A ke perusahaan B', function (): void {
    $w = bhcWorld();
    bhcBudgetLine($w, bhcCreatorIn($w['a']), '4000.00');

    $b = app(BhcMetricContext::class)->build($w['b']->id, null, '2026-03-01', '2026-03-31');

    expect($b->budgetRevenueTarget)->toBeNull();
});

it('memprorata BudgetLine tahunan pada irisan hari periode BHC bulanan', function (): void {
    $w = bhcWorld();
    $creator = bhcCreatorIn($w['a']);
    bhcBudgetLine($w, $creator, '36500.00', '2026-01-01', '2026-12-31');

    $month = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->budgetRevenueTarget;
    $year = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-01-01', '2026-12-31')->budgetRevenueTarget;

    expect($month)->toBe('3100.00')
        ->and($year)->toBe('36500.00');
});

it('menghitung bruto dan neto aset tetap valas dalam IDR dasar saat base_purchase_cost null', function (): void {
    $w = bhcWorld();
    Asset::factory()->create([
        'branch_id' => $w['b1']->id, 'status' => 'active', 'currency' => 'USD', 'exchange_rate' => '16000.000000',
        'purchase_cost' => '1000.00', 'book_value' => '600.00', 'base_purchase_cost' => null,
    ]);

    $s = bhcBuild($w, $w['b1']);

    expect($s->fixedAssetsGrossCost)->toBe('16000000.00')
        ->and($s->fixedAssetsNetBookValue)->toBe('9600000.00');
});
