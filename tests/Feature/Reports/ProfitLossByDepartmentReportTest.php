<?php

namespace Tests\Feature\Reports;

use App\Exports\ProfitLossByDepartmentReportExport;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('profit-loss-by-department');

beforeEach(function () {
    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $this->coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'status' => 'active',
    ]);

    $this->revenue = Account::factory()->create([
        'coa_version_id' => $this->coa->id,
        'code' => '41000',
        'name' => 'Pendapatan Penjualan',
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    $this->revenueOther = Account::factory()->create([
        'coa_version_id' => $this->coa->id,
        'code' => '42000',
        'name' => 'Pendapatan Lain',
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    $this->expense = Account::factory()->create([
        'coa_version_id' => $this->coa->id,
        'code' => '52000',
        'name' => 'Beban Operasional',
        'type' => 'expense',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);

    $this->branchA = Branch::factory()->create();
    $this->branchB = Branch::factory()->create();
    $this->deptA = Department::factory()->create(['name' => 'Keuangan']);
    $this->deptB = Department::factory()->create(['name' => 'Operasional']);
    // Departemen tanpa transaksi: tidak boleh muncul sebagai kolom.
    $this->deptIdle = Department::factory()->create(['name' => 'Tanpa Mutasi']);

    $this->user = createTestUserWithPermissions(['income_statement_report']);
});

/**
 * Satu jurnal posted berisi baris pendapatan (kredit) dan baris beban (debit) dengan
 * departemen dan cabang yang sama. Dipakai ulang oleh setiap tes agar tiap tes mandiri.
 */
function postPnlLines(
    Account $revenue,
    Account $expense,
    int $fiscalYearId,
    float $amount,
    ?int $branchId,
    ?int $departmentId,
): void {
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $fiscalYearId,
        'status' => 'posted',
        'branch_id' => $branchId,
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $revenue->id,
        'debit' => 0,
        'credit' => $amount,
        'branch_id' => $branchId,
        'department_id' => $departmentId,
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $expense->id,
        'debit' => $amount,
        'credit' => 0,
        'branch_id' => $branchId,
        'department_id' => $departmentId,
    ]);
}

/**
 * Data uji lengkap: dept A, dept B, tanpa departemen, dua cabang, dan satu akun pendapatan lain.
 */
function seedPnlJournal(object $t): void
{
    postPnlLines($t->revenue, $t->expense, $t->fiscalYear->id, 1000, $t->branchA->id, $t->deptA->id);
    postPnlLines($t->revenue, $t->expense, $t->fiscalYear->id, 400, $t->branchA->id, $t->deptB->id);
    postPnlLines($t->revenue, $t->expense, $t->fiscalYear->id, 250, $t->branchB->id, $t->deptA->id);
    postPnlLines($t->revenue, $t->expense, $t->fiscalYear->id, 100, $t->branchA->id, null);
    postPnlLines($t->revenueOther, $t->expense, $t->fiscalYear->id, 50, $t->branchB->id, null);
}

/**
 * Laba Rugi biasa (tanpa filter departemen) sebagai pembanding invarian.
 */
function plainIncomeStatement(int $fiscalYearId, ?int $branchId = null): array
{
    return app(FinancialReportService::class)->getIncomeStatement($fiscalYearId, null, $branchId)['totals'];
}

/**
 * @return array<string, mixed>
 */
function pivotReport(int $fiscalYearId, ?int $branchId = null): array
{
    return app(FinancialReportService::class)->getProfitLossByDepartment($fiscalYearId, $branchId);
}

/**
 * Kunci kolom departemen (id atau 'none') dari laporan pivot.
 *
 * @return list<string>
 */
function departmentKeys(array $report): array
{
    return array_column($report['departments'], 'key');
}

test('kolom total per akun sama dengan saldo Laba Rugi biasa', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $plain = app(FinancialReportService::class)->getIncomeStatement($this->fiscalYear->id);

    $plainByCode = collect([...$plain['revenues'], ...$plain['expenses']])->keyBy('code');

    foreach ([...$report['revenues'], ...$report['expenses']] as $row) {
        expect((float) $row['total'])->toBe((float) $plainByCode[$row['code']]['balance'], "akun {$row['code']}");
    }
});

test('laba bersih total pivot sama dengan total Laba Rugi biasa', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $plain = plainIncomeStatement($this->fiscalYear->id);

    expect((float) $report['totals']['revenue']['total'])->toBe((float) $plain['revenue'])
        ->and((float) $report['totals']['expense']['total'])->toBe((float) $plain['expense'])
        ->and((float) $report['totals']['net_income']['total'])->toBe((float) $plain['net_income']);
});

test('jumlah kolom departemen dan tanpa departemen sama dengan total', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $keys = departmentKeys($report);

    foreach ([...$report['revenues'], ...$report['expenses']] as $row) {
        $sum = array_sum(array_map(fn (string $key) => (float) $row['by_department'][$key], $keys));

        expect($sum)->toBe((float) $row['total'], "akun {$row['code']}");
    }

    foreach (['revenue', 'expense', 'net_income'] as $type) {
        $sum = array_sum(array_map(
            fn (string $key) => (float) $report['totals'][$type]['by_department'][$key],
            $keys,
        ));

        expect($sum)->toBe((float) $report['totals'][$type]['total'], "total {$type}");
    }
});

test('setiap kolom departemen sama dengan filter departemen Laba Rugi biasa', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $service = app(FinancialReportService::class);

    foreach ($report['departments'] as $department) {
        $key = $department['key'];
        $filtered = $department['id'] !== null
            ? $service->getIncomeStatement($this->fiscalYear->id, null, null, $department['id'])['totals']
            : $service->getIncomeStatement($this->fiscalYear->id, null, null, null, withoutDepartment: true)['totals'];

        expect((float) $report['totals']['revenue']['by_department'][$key])->toBe((float) $filtered['revenue'], "revenue {$key}")
            ->and((float) $report['totals']['expense']['by_department'][$key])->toBe((float) $filtered['expense'], "expense {$key}");
    }
});

test('baris tanpa departemen masuk kolom none tanpa alokasi dan total tidak berubah', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);

    // Baris tanpa departemen: pendapatan 100 (akun 41000) dan 50 (akun 42000).
    $revenueRow = collect($report['revenues'])->firstWhere('code', '41000');
    $otherRow = collect($report['revenues'])->firstWhere('code', '42000');

    expect((float) $revenueRow['by_department']['none'])->toBe(100.0)
        ->and((float) $otherRow['by_department']['none'])->toBe(50.0)
        ->and((float) $revenueRow['total'])->toBe(1750.0);
});

test('departemen tanpa transaksi tidak muncul sebagai kolom', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $names = array_column($report['departments'], 'name');

    expect($names)->toContain('Keuangan', 'Operasional')
        ->and($names)->not->toContain('Tanpa Mutasi');
});

test('kolom departemen tanpa departemen berada terakhir sebelum total', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id);
    $keys = departmentKeys($report);

    expect(end($keys))->toBe('none');
});

test('hanya akun pendapatan dan beban yang muncul', function () {
    seedPnlJournal($this);

    // Akun neraca yang punya mutasi tidak boleh ikut.
    $asset = Account::factory()->create([
        'coa_version_id' => $this->coa->id,
        'code' => '11000',
        'name' => 'Kas',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    postPnlLines($asset, $this->expense, $this->fiscalYear->id, 999, $this->branchA->id, $this->deptA->id);

    $codes = array_column(array_merge(pivotReport($this->fiscalYear->id)['revenues'], pivotReport($this->fiscalYear->id)['expenses']), 'code');

    expect($codes)->not->toContain('11000');
});

test('filter cabang membatasi kolom dan total sesuai Laba Rugi cabang tersebut', function () {
    seedPnlJournal($this);

    $report = pivotReport($this->fiscalYear->id, $this->branchA->id);
    $plain = plainIncomeStatement($this->fiscalYear->id, $this->branchA->id);

    expect((float) $report['totals']['revenue']['total'])->toBe((float) $plain['revenue'])
        ->and((float) $report['totals']['net_income']['total'])->toBe((float) $plain['net_income']);
});

test('endpoint pivot menjawab 200 dengan izin dan 403 tanpa izin', function () {
    seedPnlJournal($this);

    // Pendapatan 1000+400+250+100+50 = 1800; beban 1800 (satu baris beban per jurnal) => laba 0.
    Sanctum::actingAs($this->user);
    $this->getJson("/api/reports/profit-loss-by-department?fiscal_year_id={$this->fiscalYear->id}")
        ->assertOk()
        ->assertJsonPath('report.totals.revenue.total', 1800)
        ->assertJsonPath('report.totals.net_income.total', 0);

    Sanctum::actingAs(createTestUserWithPermissions([]));
    $this->getJson("/api/reports/profit-loss-by-department?fiscal_year_id={$this->fiscalYear->id}")
        ->assertForbidden();
});

test('tanpa akun beban: expenses kosong tetapi totals.net_income tetap objek bernilai nol', function () {
    // Kondisi CI: COA tanpa akun beban sama sekali -> daftar expenses kosong.
    Account::query()->where('coa_version_id', $this->coa->id)->where('type', 'expense')->delete();

    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'status' => 'posted',
        'branch_id' => null,
    ]);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $this->revenue->id,
        'debit' => 0,
        'credit' => 500,
        'branch_id' => null,
        'department_id' => $this->deptA->id,
    ]);

    $report = pivotReport($this->fiscalYear->id);

    // Laba bersih = pendapatan - beban (beban 0) = 500; objek tetap ada walau beban kosong.
    expect($report['expenses'])->toBe([]);
    expect($report['totals']['net_income'])->toHaveKeys(['by_department', 'total']);
    expect((float) $report['totals']['net_income']['total'])->toBe(500.0);
    expect(array_keys($report['totals']['net_income']['by_department']))
        ->toEqual(departmentKeys($report));

    Sanctum::actingAs($this->user);
    $this->getJson("/api/reports/profit-loss-by-department?fiscal_year_id={$this->fiscalYear->id}")
        ->assertOk()
        ->assertJsonPath('report.expenses', [])
        ->assertJsonPath('report.totals.net_income.total', 500)
        ->assertJsonStructure(['report' => ['totals' => ['net_income' => ['by_department', 'total']]]]);
});

test('endpoint pivot mengembalikan kolom dan total yang konsisten dengan service', function () {
    seedPnlJournal($this);

    Sanctum::actingAs($this->user);
    $response = $this->getJson("/api/reports/profit-loss-by-department?fiscal_year_id={$this->fiscalYear->id}")
        ->assertOk()
        ->json('report');

    $service = pivotReport($this->fiscalYear->id);

    expect($response['departments'])->toEqual($service['departments'])
        ->and((float) $response['totals']['net_income']['total'])->toBe((float) $service['totals']['net_income']['total']);
});

test('ekspor pivot memakai header kolom yang sama dengan isi baris', function () {
    seedPnlJournal($this);

    $export = new ProfitLossByDepartmentReportExport(['fiscal_year_id' => $this->fiscalYear->id]);
    $headings = $export->headings();
    $rows = $export->collection()->all();

    expect($headings[0])->toBe('Section')
        ->and(end($headings))->toBe('Total');

    foreach ($rows as $row) {
        expect(count($row))->toBe(count($headings));
    }

    // Baris total laba bersih di kolom Total sama dengan total pivot.
    $netIncomeRow = collect($rows)->last();
    $report = pivotReport($this->fiscalYear->id);

    expect((float) end($netIncomeRow))->toBe((float) $report['totals']['net_income']['total']);
});
