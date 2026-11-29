<?php

use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class)->group('report-configurations');

/**
 * Definisi section Balance Sheet pada v1.1.1 (subset representatif).
 *
 * @return array<int, array{0: string, 1: string, 2: int, 3: string, 4: ?string, 5: ?string, 6: ?string}>
 */
function reportConfigV111BalanceSheetSections(): array
{
    return [
        ['assets_header', 'ASET', 10, ReportSection::TYPE_HEADER, null, null, null],
        ['current_assets', 'Aset Lancar', 20, ReportSection::TYPE_DETAIL, 'asset', 'current_asset', null],
        ['fixed_assets', 'Aset Tetap', 30, ReportSection::TYPE_DETAIL, 'asset', 'fixed_asset', null],
        ['paid_in_capital', 'Paid-in Capital', 110, ReportSection::TYPE_DETAIL, 'equity', 'paid_in_capital', null],
        [
            'current_year_earnings', 'Laba Bersih Tahun Berjalan', 130, ReportSection::TYPE_DETAIL,
            null, null, '{revenue} - {expense}',
        ],
    ];
}

/**
 * Simulasikan konfigurasi Balance Sheet yang sudah berjalan di v1.1.1.
 *
 * @param  array<int, string>  $omit
 * @param  array<string, array<string, mixed>>  $overrides
 */
function seedReportConfigV111BalanceSheet(array $omit = [], array $overrides = []): ReportConfiguration
{
    $config = ReportConfiguration::create([
        'code' => 'balance_sheet',
        'name' => 'Balance Sheet',
        'description' => 'Posisi keuangan perusahaan pada titik waktu tertentu (Aset = Liabilitas + Ekuitas).',
        'report_type' => ReportConfiguration::TYPE_BALANCE_SHEET,
        'is_active' => true,
    ]);

    foreach (reportConfigV111BalanceSheetSections() as $section) {
        [$code, $name, $sortOrder, $type, $accountType, $subType, $formula] = $section;

        if (in_array($code, $omit, true)) {
            continue;
        }

        ReportSection::create(array_merge([
            'report_configuration_id' => $config->id,
            'code' => $code,
            'name' => $name,
            'sort_order' => $sortOrder,
            'section_type' => $type,
            'account_type_filter' => $accountType,
            'account_sub_type_filter' => $subType,
            'account_codes' => null,
            'sign_convention' => ReportSection::SIGN_NORMAL,
            'formula' => $formula,
            'is_active' => true,
        ], $overrides[$code] ?? []));
    }

    return $config;
}

/**
 * Jalankan migrasi account_codes persis seperti `php artisan migrate`.
 */
function runReportAccountCodesMigration(): void
{
    $migration = require database_path(
        'migrations/2026_11_28_000000_add_account_codes_to_report_sections_table.php'
    );

    $migration->up();
}

test('upgrade keeps custom report sections', function () {
    $config = seedReportConfigV111BalanceSheet();
    ReportSection::create([
        'report_configuration_id' => $config->id,
        'code' => 'custom_kpi',
        'name' => 'KPI Kustom',
        'sort_order' => 999,
        'section_type' => ReportSection::TYPE_DETAIL,
        'formula' => '{total_assets} - {total_liabilities}',
        'is_active' => true,
    ]);

    runReportAccountCodesMigration();

    $custom = ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'custom_kpi')
        ->first();

    expect($custom)->not->toBeNull()
        ->and($custom->name)->toBe('KPI Kustom')
        ->and($custom->formula)->toBe('{total_assets} - {total_liabilities}')
        ->and($custom->account_codes)->toBeNull();
});

test('upgrade does not overwrite a modified default section and warns', function () {
    Log::spy();
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message) => str_contains($message, 'paid_in_capital'));

    $config = seedReportConfigV111BalanceSheet(overrides: [
        'paid_in_capital' => ['name' => 'Modal Disetor Kustom', 'formula' => '{total_equity}'],
    ]);

    runReportAccountCodesMigration();

    $section = ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'paid_in_capital')
        ->first();

    expect($section->name)->toBe('Modal Disetor Kustom')
        ->and($section->formula)->toBe('{total_equity}')
        ->and($section->account_sub_type_filter)->toBe('paid_in_capital')
        ->and($section->account_codes)->toBe(['31000']);
});

test('upgrade updates default sections that still match v1.1.1', function () {
    $config = seedReportConfigV111BalanceSheet();

    runReportAccountCodesMigration();

    $fixed = ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'fixed_assets')
        ->first();
    $paid = ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'paid_in_capital')
        ->first();

    expect($fixed->account_sub_type_filter)->toBe('non_current_asset')
        ->and($paid->account_sub_type_filter)->toBeNull()
        ->and($paid->account_codes)->toBe(['31000']);
});

test('upgrade adds missing default sections', function () {
    $config = seedReportConfigV111BalanceSheet(omit: ['fixed_assets']);

    runReportAccountCodesMigration();

    $section = ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'fixed_assets')
        ->first();

    expect($section)->not->toBeNull()
        ->and($section->name)->toBe('Aset Tetap')
        ->and($section->account_sub_type_filter)->toBe('non_current_asset');
});

test('seeder run still performs a full sync for fresh installs', function () {
    $config = seedReportConfigV111BalanceSheet();
    ReportSection::create([
        'report_configuration_id' => $config->id,
        'code' => 'legacy_custom',
        'name' => 'Legacy',
        'sort_order' => 999,
        'section_type' => ReportSection::TYPE_DETAIL,
        'is_active' => true,
    ]);

    (new ReportConfigurationSeeder)->run();

    expect(ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'legacy_custom')
        ->exists())->toBeFalse();
});
