<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, string>
 */
function dashboardReportNamespace(string $file, string $namespace): array
{
    $decoded = json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);

    return $decoded[$namespace] ?? [];
}

test('financial and aging dashboard translation keys exist in both locales', function () {
    foreach (['financialDashboard', 'agingDashboard'] as $namespace) {
        $en = dashboardReportNamespace('en.json', $namespace);
        $id = dashboardReportNamespace('id.json', $namespace);

        expect($en)->not->toBeEmpty("{$namespace} missing in en.json");
        expect(array_keys($en))->toEqual(array_keys($id), "{$namespace} keys differ");
    }
});

test('financial and aging dashboard english labels stay unchanged', function () {
    $enFinancial = dashboardReportNamespace('en.json', 'financialDashboard');
    $enAging = dashboardReportNamespace('en.json', 'agingDashboard');

    expect($enFinancial['kpi_revenue'])->toBe('Revenue')
        ->and($enFinancial['kpi_expenses'])->toBe('Expenses')
        ->and($enFinancial['kpi_net_income'])->toBe('Net Income')
        ->and($enFinancial['kpi_total_assets'])->toBe('Total Assets')
        ->and($enFinancial['kpi_total_liabilities'])->toBe('Total Liabilities')
        ->and($enFinancial['kpi_equity'])->toBe('Equity')
        ->and($enFinancial['kpi_cash_balance'])->toBe('Cash Balance')
        ->and($enFinancial['scope_company_wide'])->toBe('Company-wide')
        ->and($enFinancial['all_branches'])->toBe('All Branches')
        ->and($enFinancial['cash_flow_summary'])->toBe('Cash Flow Summary')
        ->and($enFinancial['cash_inflow'])->toBe('Cash Inflow')
        ->and($enFinancial['cash_outflow'])->toBe('Cash Outflow')
        ->and($enFinancial['net_cash_flow'])->toBe('Net Cash Flow')
        ->and($enFinancial['top_expenses'])->toBe('Top Expenses')
        ->and($enFinancial['revenue_vs_expenses'])->toBe('Revenue vs Expenses')
        ->and($enAging['total_receivables'])->toBe('Total Receivables')
        ->and($enAging['ar_overdue'])->toBe('AR Overdue')
        ->and($enAging['total_payables'])->toBe('Total Payables')
        ->and($enAging['ap_overdue'])->toBe('AP Overdue')
        ->and($enAging['receivables_ar'])->toBe('Receivables (AR)')
        ->and($enAging['payables_ap'])->toBe('Payables (AP)')
        ->and($enAging['bucket_current'])->toBe('Current')
        ->and($enAging['bucket_over_90'])->toBe('Over 90 Days')
        ->and($enAging['by_overdue_amount'])->toBe('By overdue amount, max 10')
        ->and($enAging['days_late'])->toBe('Days Late');
});

test('financial and aging dashboard indonesian labels are translated', function () {
    foreach (['financialDashboard', 'agingDashboard'] as $namespace) {
        $en = dashboardReportNamespace('en.json', $namespace);
        $id = dashboardReportNamespace('id.json', $namespace);

        foreach (array_keys($en) as $field) {
            expect($id[$field])->not->toBe(
                $en[$field],
                "{$namespace}.{$field} not translated",
            );
        }
    }

    $idFinancial = dashboardReportNamespace('id.json', 'financialDashboard');
    $idAging = dashboardReportNamespace('id.json', 'agingDashboard');

    expect($idFinancial['kpi_revenue'])->toBe('Pendapatan')
        ->and($idFinancial['kpi_net_income'])->toBe('Laba Bersih')
        ->and($idFinancial['cash_flow_summary'])->toBe('Ringkasan Arus Kas')
        ->and($idAging['total_receivables'])->toBe('Total Piutang')
        ->and($idAging['bucket_over_90'])->toBe('Lebih dari 90 Hari')
        ->and($idAging['days_late'])->toBe('Hari Terlambat');
});
