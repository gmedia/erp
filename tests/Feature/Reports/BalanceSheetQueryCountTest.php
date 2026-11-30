<?php

namespace Tests\Feature\Reports;

use App\Models\FiscalYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('reports');

beforeEach(function () {
    seed();

    $this->fiscalYear = FiscalYear::where('status', 'open')->firstOrFail();
    $this->comparisonFiscalYear = FiscalYear::where('id', '!=', $this->fiscalYear->id)
        ->orderBy('start_date')
        ->firstOrFail();
    $this->user = createTestUserWithPermissions(['balance_sheet_report']);

    $this->countBalanceSheetQueries = function (string $url): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
});

test('balance sheet endpoint stays within its query budget', function () {
    Sanctum::actingAs($this->user, ['*']);

    $count = ($this->countBalanceSheetQueries)(
        '/api/reports/balance-sheet?fiscal_year_id=' . $this->fiscalYear->id,
    );

    // Sebelum optimasi endpoint ini memakai 12 query (main). Setelah
    // FinancialReportService/ReportController dioptimalkan menjadi 9 query.
    // Batas 10 (< 11) memberi margin satu query tanpa meloloskan regresi.
    expect($count)->toBeLessThanOrEqual(10);
});

test('balance sheet endpoint with comparison year stays within its query budget', function () {
    Sanctum::actingAs($this->user, ['*']);

    $count = ($this->countBalanceSheetQueries)(
        '/api/reports/balance-sheet?fiscal_year_id=' . $this->fiscalYear->id
        . '&comparison_year_id=' . $this->comparisonFiscalYear->id,
    );

    // Sebelum optimasi jalur perbandingan memakai 18 query (main). Sekarang 13.
    // Batas 14 (< 17) memberi margin satu query tanpa meloloskan regresi.
    expect($count)->toBeLessThanOrEqual(14);
});

test('balance sheet totals remain balanced after the query optimization', function () {
    Sanctum::actingAs($this->user, ['*']);

    $report = $this->getJson('/api/reports/balance-sheet?fiscal_year_id=' . $this->fiscalYear->id)
        ->assertOk()
        ->json('report');

    expect(round($report['totals']['assets'], 2))
        ->toBe(round($report['totals']['liabilities'] + $report['totals']['equity'], 2));
});
