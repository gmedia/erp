<?php

use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Asset;
use App\Models\AttendanceRecord;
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
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WithholdingTaxSlip;
use App\Services\BusinessHealthCheck\BhcMetricContext;
use App\Support\Database\PublicUlidColumn;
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
        'ulid' => PublicUlidColumn::generate(),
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
        'ulid' => PublicUlidColumn::generate(),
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

/**
 * @return array{b: Branch, a1: Warehouse, a2: Warehouse, bw: Warehouse, mismatch: Warehouse, product: Product}
 */
function bhcOpsWorld(array $w): array
{
    $bBranch = Branch::factory()->create(['company_id' => $w['b']->id]);
    $mk = fn (Branch $br, ?int $companyId = null): Warehouse => Warehouse::factory()->create(array_filter(['branch_id' => $br->id, 'company_id' => $companyId]));

    return [
        'b' => $bBranch,
        'a1' => $mk($w['b1']),
        'a2' => $mk($w['b2']),
        'bw' => $mk($bBranch),
        // Gudang cabang perusahaan A namun ditandai milik perusahaan B: tidak boleh ikut agregat A.
        'mismatch' => $mk($w['b1'], $w['b']->id),
        'product' => Product::factory()->create(['cost' => '10.00', 'branch_id' => null]),
    ];
}

function bhcMove(Warehouse $wh, Product $p, string $at, string $in, string $out, string $balance, string $avg): void
{
    DB::table('stock_movements')->insert([
        'company_id' => null, 'product_id' => $p->id, 'warehouse_id' => $wh->id,
        'movement_type' => $out !== '0.00' ? 'sales' : 'goods_receipt', 'quantity_in' => $in, 'quantity_out' => $out,
        'balance_after' => $balance, 'unit_cost' => $avg, 'average_cost_after' => $avg, 'moved_at' => $at,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('mengisolasi persediaan, slow-moving, kedaluwarsa, opname, dan penyesuaian D3 per perusahaan dan cabang', function (): void {
    $w = bhcWorld();
    $o = bhcOpsWorld($w);
    $p = $o['product'];

    // A1: stok lama tanpa outbound (slow-moving) 100 x 10 = 1.000; lot kedaluwarsa pada stok yang sama tidak menggandakan.
    bhcMove($o['a1'], $p, '2025-12-01 09:00:00', '100.00', '0.00', '100.00', '10.00');
    DB::table('product_lots')->insert([
        'ulid' => (string) Str::ulid(), 'branch_id' => $w['b1']->id, 'company_id' => $w['a']->id, 'product_id' => $p->id,
        'warehouse_id' => $o['a1']->id, 'lot_number' => 'LOT-A1', 'expiry_date' => '2026-04-10', 'qty_on_hand' => '100.00',
        'qty_reserved' => '0.00', 'unit_cost' => '10.00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    // A2: stok lama lalu outbound terbaru (tidak slow-moving) 50 x 20 = 1.000; lot kedaluwarsa 10 x 20 = 200 berisiko.
    bhcMove($o['a2'], $p, '2025-11-01 09:00:00', '60.00', '0.00', '60.00', '20.00');
    bhcMove($o['a2'], $p, '2026-03-10 09:00:00', '0.00', '10.00', '50.00', '20.00');
    DB::table('product_lots')->insert([
        'ulid' => (string) Str::ulid(), 'branch_id' => $w['b2']->id, 'company_id' => $w['a']->id, 'product_id' => $p->id,
        'warehouse_id' => $o['a2']->id, 'lot_number' => 'LOT-A2', 'expiry_date' => '2026-04-15', 'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00', 'unit_cost' => '20.00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    // Perusahaan B dan gudang ber-company_id berbeda: harus terkecualikan.
    bhcMove($o['bw'], $p, '2025-12-01 09:00:00', '999.00', '0.00', '999.00', '10.00');
    bhcMove($o['mismatch'], $p, '2025-12-01 09:00:00', '777.00', '0.00', '777.00', '10.00');

    $company = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28')->operations;
    $branch1 = app(BhcMetricContext::class)->build($w['a']->id, $w['b1']->id, '2026-03-01', '2026-03-31')->operations;
    $other = app(BhcMetricContext::class)->build($w['b']->id, null, '2026-03-01', '2026-03-31')->operations;

    expect($company->inventoryValue)->toBe('2000.00')
        ->and($company->openingInventoryValue)->toBe('2200.00')
        ->and($company->averageInventoryValue)->toBe('2100.00')
        ->and($company->atRiskInventoryValue)->toBe('1200.00')
        ->and($branch1->inventoryValue)->toBe('1000.00')
        ->and($branch1->atRiskInventoryValue)->toBe('1000.00')
        ->and($other->inventoryValue)->toBe('9990.00');
});

it('mengisolasi opname dan penyesuaian stok D3 serta ketepatan PO dan produksi per cabang', function (): void {
    $w = bhcWorld();
    $o = bhcOpsWorld($w);
    $p = $o['product'];
    bhcMove($o['a1'], $p, '2026-01-05 09:00:00', '100.00', '0.00', '100.00', '10.00');

    $stocktake = fn (Warehouse $wh, string $variance): int => tap(DB::table('inventory_stocktakes')->insertGetId([
        'ulid' => PublicUlidColumn::generate(), 'warehouse_id' => $wh->id, 'stocktake_date' => '2026-03-15', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]), fn (int $id) => DB::table('inventory_stocktake_items')->insert([
        'inventory_stocktake_id' => $id, 'product_id' => $p->id, 'unit_id' => $p->unit_id, 'system_quantity' => '100.00',
        'counted_quantity' => '95.00', 'variance' => $variance, 'result' => 'deficit', 'created_at' => now(), 'updated_at' => now(),
    ]));
    $stocktake($o['a1'], '-5.00');
    $stocktake($o['bw'], '-50.00');

    $adjust = fn (Warehouse $wh, string $cost, ?int $stocktakeId = null) => DB::table('stock_adjustment_items')->insert([
        'stock_adjustment_id' => DB::table('stock_adjustments')->insertGetId([
            'ulid' => PublicUlidColumn::generate(), 'company_id' => $wh->branch->company_id, 'warehouse_id' => $wh->id, 'adjustment_date' => '2026-03-20', 'adjustment_type' => 'damage',
            'status' => 'approved', 'inventory_stocktake_id' => $stocktakeId, 'created_at' => now(), 'updated_at' => now(),
        ]),
        'product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity_before' => '100.00', 'quantity_adjusted' => '-3.00', 'quantity_after' => '97.00',
        'unit_cost' => '10.00', 'total_cost' => $cost, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $adjust($o['a1'], '-30.00');
    $adjust($o['a2'], '-70.00');
    $adjust($o['bw'], '-9000.00');

    $supplier = Supplier::factory()->create();
    $po = fn (Warehouse $wh, int $companyId, string $due, string $status, ?string $receivedAt): int => tap(DB::table('purchase_orders')->insertGetId([
        'ulid' => (string) Str::ulid(), 'company_id' => $companyId, 'supplier_id' => $supplier->id, 'warehouse_id' => $wh->id, 'order_date' => '2026-03-01',
        'expected_delivery_date' => $due, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
    ]), function (int $id) use ($receivedAt, $wh): void {
        if ($receivedAt !== null) {
            DB::table('goods_receipts')->insert([
                'ulid' => (string) Str::ulid(), 'purchase_order_id' => $id, 'warehouse_id' => $wh->id, 'receipt_date' => $receivedAt, 'status' => 'confirmed',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });
    $po($o['a1'], $w['a']->id, '2026-03-10', 'fully_received', '2026-03-09');
    $po($o['a2'], $w['a']->id, '2026-03-12', 'confirmed', null);
    $po($o['bw'], $w['b']->id, '2026-03-10', 'fully_received', '2026-03-09');
    $po($o['a1'], $w['a']->id, '2026-03-11', 'draft', null);

    $prod = fn (?int $companyId, int $branchId, string $cost) => DB::table('production_orders')->insert([
        'ulid' => (string) Str::ulid(), 'order_number' => 'PRD-' . Str::random(8), 'product_id' => $p->id, 'branch_id' => $branchId,
        'company_id' => $companyId, 'quantity' => '10.00', 'status' => 'completed', 'actual_end_date' => '2026-03-20', 'total_cost' => $cost,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $prod($w['a']->id, $w['b1']->id, '500.00');
    $prod($w['b']->id, $o['b']->id, '9999.00');

    $variance = Account::factory()->create([
        'coa_version_id' => $w['acc']['cogs']->coa_version_id, 'code' => '51200', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true,
    ]);
    bhcJournal($w, $w['a'], $w['b1'], '2026-03-12', $variance, $w['acc']['cash'], '80.00');

    $company = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->operations;
    $branch1 = app(BhcMetricContext::class)->build($w['a']->id, $w['b1']->id, '2026-03-01', '2026-03-31')->operations;

    expect($company->stocktakeVarianceValue)->toBe('50.00')->and($company->stocktakeCount)->toBe(1)
        ->and($company->stockAdjustmentValue)->toBe('100.00')->and($company->adjustmentCount)->toBe(2)
        ->and($company->purchaseOrdersDue)->toBe(2)->and($company->purchaseOrdersOnTime)->toBe(1)
        ->and($company->productionOrderCount)->toBe(1)->and($company->productionCost)->toBe('500.00')
        ->and($company->productionVariance)->toBe('80.00')
        ->and($branch1->stockAdjustmentValue)->toBe('30.00')->and($branch1->adjustmentCount)->toBe(1)
        ->and($branch1->purchaseOrdersDue)->toBe(1)->and($branch1->purchaseOrdersOnTime)->toBe(1)
        ->and($branch1->productionOrderCount)->toBe(1);
});

it('mengisolasi payroll, absensi, dan lembur D5 lewat employment aktif per perusahaan dan cabang', function (): void {
    $w = bhcWorld();
    $bBranch = Branch::factory()->create(['company_id' => $w['b']->id]);
    $staff = function (Company $company, Branch $branch, bool $current = true): Employee {
        $employee = Employee::factory()->create();
        Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $company->id, 'branch_id' => $branch->id, 'is_current' => $current]);

        return $employee;
    };
    $e1 = $staff($w['a'], $w['b1']);
    $e3 = $staff($w['a'], $w['b2']);
    $e2 = $staff($w['b'], $bBranch);
    $e4 = $staff($w['a'], $w['b1'], false);

    $att = fn (Employee $e, string $date, string $status, Branch $recordBranch) => AttendanceRecord::factory()->create([
        'employee_id' => $e->id, 'branch_id' => $recordBranch->id, 'company_id' => $w['a']->id, 'attendance_date' => $date, 'status' => $status,
    ]);
    foreach (['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06'] as $d) {
        $att($e1, $d, 'present', $w['b1']);
    }
    $att($e1, '2026-03-09', 'absent', $w['b1']);
    $att($e1, '2026-03-10', 'holiday', $w['b1']);
    $att($e3, '2026-03-02', 'late', $w['b2']);
    $att($e3, '2026-03-03', 'present', $w['b2']);
    // Catatan berlabel perusahaan/cabang A tetapi karyawannya bukan karyawan aktif A: tidak boleh terhitung.
    $att($e2, '2026-03-02', 'present', $w['b1']);
    $att($e4, '2026-03-02', 'present', $w['b1']);

    $ot = fn (Employee $e, Branch $br, string $status, int $minutes) => OvertimeRequest::factory()->create([
        'employee_id' => $e->id, 'branch_id' => $br->id, 'company_id' => $w['a']->id, 'overtime_date' => '2026-03-11', 'status' => $status, 'duration_minutes' => $minutes,
    ]);
    $ot($e1, $w['b1'], 'approved', 180);
    $ot($e3, $w['b2'], 'approved', 120);
    $ot($e1, $w['b1'], 'draft', 600);
    $ot($e2, $w['b1'], 'approved', 600);

    $run = function (Branch $br, ?int $companyId, string $status, string $gross, string $bpjs, string $base, string $overtime, int $month = 3) use ($e1): void {
        $r = PayrollRun::factory()->create([
            'branch_id' => $br->id, 'company_id' => $companyId, 'period_month' => $month, 'status' => $status,
            'total_gross' => $gross, 'total_bpjs_employer' => $bpjs,
        ]);
        PayrollItem::factory()->create(['payroll_run_id' => $r->id, 'employee_id' => $e1->id, 'branch_id' => $br->id, 'base_salary' => $base, 'overtime_amount' => $overtime]);
    };
    $run($w['b1'], $w['a']->id, 'posted', '1000.00', '100.00', '800.00', '50.00');
    $run($w['b2'], null, 'paid', '500.00', '50.00', '400.00', '10.00');
    $run(Branch::factory()->create(['company_id' => $w['a']->id]), $w['a']->id, 'draft', '9000.00', '900.00', '9000.00', '900.00');
    $run($bBranch, $w['b']->id, 'posted', '7000.00', '700.00', '7000.00', '700.00');

    $company = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->workforce;
    $branch1 = app(BhcMetricContext::class)->build($w['a']->id, $w['b1']->id, '2026-03-01', '2026-03-31')->workforce;
    $other = app(BhcMetricContext::class)->build($w['b']->id, null, '2026-03-01', '2026-03-31')->workforce;

    // Perusahaan B: karyawannya aktif di B, tetapi seluruh catatan absensi/lembur bercabang & berlabel perusahaan A.
    expect($other->attendanceExpectedDays)->toBe(0)->and($other->attendanceAttendedDays)->toBe(0)
        ->and($other->overtimeApprovedHours)->toBe('0.00');

    expect($company->payrollRunCost)->toBe('1650.00')->and($company->payrollRunCount)->toBe(2)
        ->and($company->payrollBaseSalary)->toBe('1200.00')->and($company->payrollOvertimeAmount)->toBe('60.00')
        ->and($company->attendanceExpectedDays)->toBe(8)->and($company->attendanceAttendedDays)->toBe(7)
        ->and($company->overtimeApprovedHours)->toBe('5.00')
        ->and($branch1->payrollRunCost)->toBe('1100.00')->and($branch1->payrollRunCount)->toBe(1)
        ->and($branch1->attendanceExpectedDays)->toBe(6)->and($branch1->attendanceAttendedDays)->toBe(5)
        ->and($branch1->overtimeApprovedHours)->toBe('3.00');
});

it('mengisolasi dokumen pajak, ketepatan bayar tagihan, dan integritas buku besar D6 per perusahaan dan cabang', function (): void {
    $w = bhcWorld();
    $bBranch = Branch::factory()->create(['company_id' => $w['b']->id]);

    $invoice = fn (Branch $br, int $companyId, int $year, int $month, string $status = 'draft') => TaxInvoice::factory()->create([
        'branch_id' => $br->id, 'company_id' => $companyId, 'tax_period_year' => $year, 'tax_period_month' => $month, 'status' => $status,
        'tax_date' => sprintf('%04d-%02d-15', $year, $month),
    ]);
    $invoice($w['b1'], $w['a']->id, 2026, 1);
    $invoice($w['b2'], $w['a']->id, 2026, 2);
    $invoice($w['b1'], $w['a']->id, 2026, 3);
    $invoice($w['b1'], $w['a']->id, 2026, 1, 'reported');
    $invoice($bBranch, $w['b']->id, 2026, 1);

    $slip = fn (Branch $br, int $companyId, int $month, string $direction = 'payable_withheld') => WithholdingTaxSlip::factory()->create([
        'branch_id' => $br->id, 'company_id' => $companyId, 'tax_period_year' => 2026, 'tax_period_month' => $month, 'direction' => $direction,
        'slip_date' => sprintf('2026-%02d-20', $month), 'status' => 'issued',
    ]);
    $slip($w['b1'], $w['a']->id, 1);
    $slip($w['b1'], $w['a']->id, 3);
    $slip($w['b1'], $w['a']->id, 1, 'receivable_credit');
    $slip($bBranch, $w['b']->id, 1);

    $supplier = Supplier::factory()->create();
    $bill = function (Branch $br, int $companyId, string $due, string $status, ?string $paidAt) use ($w, $supplier): void {
        $b = SupplierBill::factory()->create([
            'branch_id' => $br->id, 'company_id' => $companyId, 'supplier_id' => $supplier->id, 'fiscal_year_id' => $w['fy']->id,
            'bill_date' => '2026-02-01', 'due_date' => $due, 'status' => $status,
        ]);
        if ($paidAt !== null) {
            $payment = DB::table('ap_payments')->insertGetId([
                'ulid' => (string) Str::ulid(), 'company_id' => $companyId, 'supplier_id' => $supplier->id, 'branch_id' => $br->id, 'fiscal_year_id' => $w['fy']->id,
                'payment_date' => $paidAt, 'bank_account_id' => $w['acc']['cash']->id, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ap_payment_allocations')->insert([
                'ap_payment_id' => $payment, 'supplier_bill_id' => $b->id, 'allocated_amount' => '100.00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    };
    $bill($w['b1'], $w['a']->id, '2026-03-10', 'paid', '2026-03-09');
    $bill($w['b1'], $w['a']->id, '2026-03-12', 'paid', '2026-03-20');
    $bill($w['b2'], $w['a']->id, '2026-03-15', 'confirmed', null);
    $bill($w['b1'], $w['a']->id, '2026-03-16', 'draft', null);
    $bill($bBranch, $w['b']->id, '2026-03-10', 'paid', '2026-03-09');

    // Jurnal tidak berimbang (satu sisi) pada perusahaan A, draft lampau, dan jurnal perusahaan B.
    $c = $w['acc'];
    $lone = DB::table('journal_entries')->insertGetId([
        'ulid' => PublicUlidColumn::generate(),
        'company_id' => $w['a']->id, 'branch_id' => $w['b1']->id, 'fiscal_year_id' => $w['fy']->id, 'entry_number' => 'JV-BHC-LONE',
        'entry_date' => '2026-03-05', 'description' => 'Jurnal tidak berimbang', 'status' => 'posted', 'journal_type' => 'general',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('journal_entry_lines')->insert(['journal_entry_id' => $lone, 'account_id' => $c['cash']->id, 'branch_id' => $w['b1']->id, 'debit' => '123.00', 'credit' => 0, 'created_at' => now(), 'updated_at' => now()]);
    bhcJournal($w, $w['a'], $w['b1'], '2026-02-10', $c['cash'], $c['rev'], '100.00', 'draft');
    bhcJournal($w, $w['a'], $w['b2'], '2026-02-11', $c['cash'], $c['rev'], '100.00', 'draft');
    bhcJournal($w, $w['b'], null, '2026-02-12', $c['cash'], $c['rev'], '100.00', 'draft');
    bhcJournal($w, $w['b'], null, '2026-03-12', $c['cash'], $c['rev'], '55555.00');

    $company = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->compliance;
    $branch1 = app(BhcMetricContext::class)->build($w['a']->id, $w['b1']->id, '2026-03-01', '2026-03-31')->compliance;
    $other = app(BhcMetricContext::class)->build($w['b']->id, null, '2026-03-01', '2026-03-31')->compliance;

    expect($company->draftTaxInvoicesOverdue)->toBe(2)->and($company->unremittedWithholdingSlips)->toBe(1)
        ->and($company->taxDocumentCount)->toBe(7)
        ->and($company->billsDue)->toBe(3)->and($company->billsPaidOnTime)->toBe(1)
        ->and($company->trialBalanceDifference)->toBe('123.00')
        ->and($company->priorDraftJournalEntries)->toBe(2)
        ->and($branch1->draftTaxInvoicesOverdue)->toBe(1)->and($branch1->unremittedWithholdingSlips)->toBe(1)
        ->and($branch1->billsDue)->toBe(2)->and($branch1->billsPaidOnTime)->toBe(1)
        ->and($branch1->trialBalanceDifference)->toBe('123.00')
        ->and($branch1->priorDraftJournalEntries)->toBe(1)
        ->and($other->draftTaxInvoicesOverdue)->toBe(1)->and($other->billsDue)->toBe(1)
        ->and($other->trialBalanceDifference)->toBe('0.00')->and($other->priorDraftJournalEntries)->toBe(1);
});

it('tidak membocorkan penutupan periode legacy company_id NULL ke perusahaan non-default', function (): void {
    $w = bhcWorld();
    PeriodClosing::factory()->create([
        'company_id' => null, 'fiscal_year_id' => $w['fy']->id, 'period_month' => 2, 'period_year' => 2026,
        'closing_type' => 'monthly', 'status' => 'closed', 'retained_earnings_account_id' => $w['acc']['equity']->id,
        'created_by' => User::factory()->create()->id,
    ]);

    $default = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28');
    $other = app(BhcMetricContext::class)->build($w['b']->id, null, '2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28');

    expect($default->previousMonthClosed)->toBeTrue()
        ->and($other->previousMonthClosed)->toBeFalse();
});

it('mengabaikan dokumen pajak batal/void pada penyebut dan menghitung bukti potong teralokasi sebagai tertunggak', function (): void {
    $w = bhcWorld();

    TaxInvoice::factory()->create(['branch_id' => $w['b1']->id, 'company_id' => $w['a']->id, 'tax_period_year' => 2026, 'tax_period_month' => 1, 'status' => 'draft', 'tax_date' => '2026-01-15']);
    TaxInvoice::factory()->create(['branch_id' => $w['b1']->id, 'company_id' => $w['a']->id, 'tax_period_year' => 2026, 'tax_period_month' => 1, 'status' => 'cancelled', 'tax_date' => '2026-01-16']);
    $slip = fn (string $status) => WithholdingTaxSlip::factory()->create([
        'branch_id' => $w['b1']->id, 'company_id' => $w['a']->id, 'tax_period_year' => 2026, 'tax_period_month' => 1,
        'direction' => 'payable_withheld', 'slip_date' => '2026-01-20', 'status' => $status,
    ]);
    $slip('allocated');
    $slip('void');
    $slip('exported');

    $c = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->compliance;

    // Faktur batal & bukti potong void tidak masuk penyebut: 1 faktur + 2 bukti (allocated, exported) = 3.
    expect($c->taxDocumentCount)->toBe(3)
        ->and($c->unremittedWithholdingSlips)->toBe(1);
});

it('mendeteksi jurnal draft lintas cabang (branch_id NULL) yang memiliki baris pada cabang terkait', function (): void {
    $w = bhcWorld();
    $c = $w['acc'];
    $id = DB::table('journal_entries')->insertGetId([
        'ulid' => PublicUlidColumn::generate(),
        'company_id' => $w['a']->id, 'branch_id' => null, 'fiscal_year_id' => $w['fy']->id, 'entry_number' => 'JV-BHC-XBR',
        'entry_date' => '2026-02-10', 'description' => 'Jurnal lintas cabang', 'status' => 'draft', 'journal_type' => 'general',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('journal_entry_lines')->insert([
        ['journal_entry_id' => $id, 'account_id' => $c['cash']->id, 'branch_id' => $w['b1']->id, 'debit' => '50.00', 'credit' => 0, 'created_at' => now(), 'updated_at' => now()],
        ['journal_entry_id' => $id, 'account_id' => $c['rev']->id, 'branch_id' => $w['b2']->id, 'debit' => 0, 'credit' => '50.00', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $branch1 = app(BhcMetricContext::class)->build($w['a']->id, $w['b1']->id, '2026-03-01', '2026-03-31')->compliance;
    $branch2 = app(BhcMetricContext::class)->build($w['a']->id, $w['b2']->id, '2026-03-01', '2026-03-31')->compliance;
    $company = app(BhcMetricContext::class)->build($w['a']->id, null, '2026-03-01', '2026-03-31')->compliance;

    expect($branch1->priorDraftJournalEntries)->toBe(1)
        ->and($branch2->priorDraftJournalEntries)->toBe(1)
        ->and($company->priorDraftJournalEntries)->toBe(1);
});
