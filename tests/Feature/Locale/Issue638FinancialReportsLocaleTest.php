<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, mixed>
 */
function issue638LocaleJson(string $file): array
{
    return json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);
}

function issue638LocaleLookup(string $file, string $dottedKey): ?string
{
    $node = issue638LocaleJson($file);

    foreach (explode('.', $dottedKey) as $segment) {
        if (! is_array($node) || ! array_key_exists($segment, $node)) {
            return null;
        }

        $node = $node[$segment];
    }

    return is_string($node) ? $node : null;
}

test('issue 638 financial report labels keep their english text', function () {
    expect(issue638LocaleLookup('en.json', 'reports.sections.paid_in_capital'))
        ->toBe('Paid-in Capital')
        ->and(issue638LocaleLookup('en.json', 'reports.financial.export'))
        ->toBe('Export')
        ->and(issue638LocaleLookup('en.json', 'reports.financial.exporting'))
        ->toBe('Exporting...')
        ->and(issue638LocaleLookup('en.json', 'reports.financial.fiscal_status.open'))
        ->toBe('Open')
        ->and(issue638LocaleLookup('en.json', 'reports.financial.fiscal_status.closed'))
        ->toBe('Closed')
        ->and(issue638LocaleLookup('en.json', 'reports.financial.fiscal_status.locked'))
        ->toBe('Locked')
        ->and(issue638LocaleLookup('en.json', 'column.account_code'))
        ->toBe('Account Code')
        ->and(issue638LocaleLookup('en.json', 'column.actual'))
        ->toBe('Actual')
        ->and(issue638LocaleLookup('en.json', 'column.available'))
        ->toBe('Available')
        ->and(issue638LocaleLookup('en.json', 'column.variance_percent'))
        ->toBe('Variance %');
});

test('issue 638 financial report labels are translated in locale id', function () {
    expect(issue638LocaleLookup('id.json', 'reports.sections.paid_in_capital'))
        ->toBe('Modal Disetor')
        ->and(issue638LocaleLookup('id.json', 'reports.financial.export'))
        ->toBe('Ekspor')
        ->and(issue638LocaleLookup('id.json', 'reports.financial.exporting'))
        ->toBe('Mengekspor...')
        ->and(issue638LocaleLookup('id.json', 'reports.financial.fiscal_status.open'))
        ->toBe('Terbuka')
        ->and(issue638LocaleLookup('id.json', 'reports.financial.fiscal_status.closed'))
        ->toBe('Ditutup')
        ->and(issue638LocaleLookup('id.json', 'reports.financial.fiscal_status.locked'))
        ->toBe('Terkunci')
        ->and(issue638LocaleLookup('id.json', 'column.account_code'))
        ->toBe('Kode Akun')
        ->and(issue638LocaleLookup('id.json', 'column.actual'))
        ->toBe('Realisasi')
        ->and(issue638LocaleLookup('id.json', 'column.available'))
        ->toBe('Tersedia')
        ->and(issue638LocaleLookup('id.json', 'column.variance_percent'))
        ->toBe('Varians %');
});

test('issue 638 fiscal status keys are complete in both locales', function () {
    $statuses = ['open', 'closed', 'locked'];

    foreach ($statuses as $status) {
        $key = "reports.financial.fiscal_status.{$status}";

        expect(issue638LocaleLookup('en.json', $key))->not->toBeNull()
            ->and(issue638LocaleLookup('id.json', $key))->not->toBeNull()
            ->and(issue638LocaleLookup('id.json', $key))
            ->not->toBe(issue638LocaleLookup('en.json', $key));
    }
});

test('issue 638 budget variance report uses translatable labels', function () {
    $columns = File::get(base_path('resources/js/components/reports/budget-variance/Columns.tsx'));

    expect($columns)->toContain('filter.account_type_')
        ->and($columns)->toContain('column.account_code')
        ->and($columns)->toContain('column.variance_percent')
        ->and($columns)->toContain('getVarianceStatusLabel')
        ->and($columns)->not->toContain("label: 'Account Code'")
        ->and($columns)->not->toContain("within_budget: 'Within Budget'");
});

test('issue 638 financial report shell and export button use locale keys', function () {
    $shell = File::get(base_path('resources/js/components/reports/financial/FinancialReportPageShell.tsx'));
    $exportButton = File::get(base_path('resources/js/components/reports/financial/FinancialReportExportButton.tsx'));

    expect($shell)->toContain('reports.financial.fiscal_status.')
        ->and($shell)->toContain('column.compare_fiscal_year')
        ->and($exportButton)->toContain('reports.financial.export')
        ->and($exportButton)->toContain('reports.financial.exporting');
});
