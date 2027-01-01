<?php

use App\Actions\PeriodClosings\ClosePeriodAction;
use App\DTOs\Pdf\FinancialReportDocument;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Models\Setting;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';
require_once __DIR__ . '/../../Support/FinancialReportPdfFixtures.php';

uses(RefreshDatabase::class)->group('financial-report-pdf');

const FIN_PDF_LANDSCAPE = '/MediaBox [0.000 0.000 841.890 595.280]';
const FIN_PDF_PORTRAIT = '/MediaBox [0.000 0.000 595.280 841.890]';

dataset('financial reports', array_keys(FIN_PDF_PERMISSIONS));

beforeEach(function () {
    $this->world = finPdfWorld();
    $this->yearId = $this->world['current']['year']->id;
    Sanctum::actingAs(createTestUserWithPermissions(array_values(FIN_PDF_PERMISSIONS)), ['*']);
});

afterEach(function () {
    Carbon::setTestNow();
    Setting::clearSharedCache();
});

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, string>  $filters  nama filter => kunci di $world, atau nilai apa adanya
 * @return array<string, mixed>
 */
function finPdfFilters(array $world, array $filters): array
{
    return ['fiscal_year_id' => $world['current']['year']->id, ...array_map(fn (string $value): mixed => match ($value) {
        'previous' => $world['previous']['year']->id,
        'north', 'south', 'retail', 'project' => $world[$value]->id,
        default => $value,
    }, $filters)];
}

function finPdfClosePreviousYear(array $world): void
{
    app(ClosePeriodAction::class)->execute(PeriodClosing::factory()->annual()->create([
        'fiscal_year_id' => $world['previous']['year']->id,
        'period_year' => 2025,
        'period_month' => null,
        'status' => 'draft',
        'retained_earnings_account_id' => $world['previous']['accounts']['32000']->id,
    ]));
}

test('setiap baris dan total di PDF sama dengan laporan di layar', function (string $report, array $filters) {
    (new ReportConfigurationSeeder)->run();
    $filters = finPdfFilters($this->world, $filters);
    $json = finPdfScreen($report, $filters);
    $expected = finPdfExpectedRows($report, $json);

    expect(finPdfText($report, $filters))->toContain(...$expected)
        ->and(count($expected))->toBeGreaterThan(4);
})->with([
    'laba rugi' => ['income-statement', []],
    'laba rugi dengan pembanding' => ['income-statement', ['comparison_year_id' => 'previous']],
    'laba rugi cabang rugi' => ['income-statement', ['comparison_year_id' => 'previous', 'branch_id' => 'south']],
    'laba rugi departemen' => ['income-statement', ['comparison_year_id' => 'previous', 'department_id' => 'retail']],
    'laba rugi tanpa departemen' => ['income-statement', ['department_id' => 'none']],
    'psak 118' => ['income-statement', ['presentation' => 'psak118']],
    'psak 118 semua filter' => ['income-statement', [
        'presentation' => 'psak118', 'comparison_year_id' => 'previous', 'branch_id' => 'south', 'department_id' => 'project',
    ]],
    'neraca' => ['balance-sheet', []],
    'neraca dengan pembanding dan cabang' => ['balance-sheet', ['comparison_year_id' => 'previous', 'branch_id' => 'north']],
    'arus kas' => ['cash-flow', []],
    'arus kas cabang' => ['cash-flow', ['branch_id' => 'south']],
    'neraca saldo' => ['trial-balance', []],
    'neraca saldo cabang' => ['trial-balance', ['branch_id' => 'north']],
    // Tanpa tahun pembanding, layar memakai tahun sebelumnya.
    'perbandingan bawaan' => ['comparative', []],
    'perbandingan cabang' => ['comparative', ['comparison_year_id' => 'previous', 'branch_id' => 'south']],
    'per departemen' => ['profit-loss-by-department', []],
    'per departemen cabang' => ['profit-loss-by-department', ['branch_id' => 'south']],
]);

test('ringkasan konfigurasi laporan ikut tercetak', function (string $report) {
    (new ReportConfigurationSeeder)->run();
    $filters = ['fiscal_year_id' => $this->yearId];
    $labels = data_get(translationsAll('en'), 'reports.sections');
    $values = collect(finPdfScreen($report, $filters)['computed_sections'])
        ->whereIn('section_type', ['subtotal', 'total', 'line_item'])
        ->map(fn (array $section): string => ($labels[$section['code']] ?? $section['name']) . ' ' . finPdfAmount($section['value']));

    expect($values)->not->toBeEmpty()
        ->and(finPdfText($report, $filters))->toContain(...$values->values()->all());
})->with(['trial-balance', 'balance-sheet', 'income-statement', 'cash-flow']);

test('tahun yang sudah ditutup tetap sama dengan layar, juga sebagai pembanding', function (string $report) {
    finPdfClosePreviousYear($this->world);
    $previousId = $this->world['previous']['year']->id;

    foreach ([['fiscal_year_id' => $previousId], ['fiscal_year_id' => $this->yearId, 'comparison_year_id' => $previousId]] as $filters) {
        expect(finPdfText($report, $filters))->toContain(...finPdfExpectedRows($report, finPdfScreen($report, $filters)));
    }

    // Jurnal penutup tidak membuat laba rugi menjadi nol, tetapi memindahkan laba ke laba ditahan.
    if ($report === 'income-statement') {
        expect(finPdfText($report, ['fiscal_year_id' => $previousId]))->toContain('Net Income 1.750.000,25');
    }
    if ($report === 'trial-balance') {
        expect(finPdfText($report, ['fiscal_year_id' => $previousId]))->toContain('32000 Laba Ditahan Equity - 1.750.000');
    }
})->with('financial reports');

test('kop, judul, filter, dan waktu cetak tampil dalam bahasa pengguna', function () {
    Carbon::setTestNow('2026-12-30 08:15:00');
    docPdfSetting('currency', 'IDR');
    docPdfSetting('date_format', 'd M Y');
    Setting::clearSharedCache();
    $filters = finPdfFilters($this->world, ['comparison_year_id' => 'previous', 'branch_id' => 'north', 'department_id' => 'retail']);

    expect(finPdfText('income-statement', $filters, 'id'))->toContain(
        'PT Maju Contoh Bersama',
        '0123456789012345',
        'Laporan Laba Rugi',
        'Tahun Fiskal 2026 (01 Jan 2026 - 31 Des 2026)',
        'Tahun Pembanding 2025 (01 Jan 2025 - 31 Des 2025)',
        'Cabang Cabang Utara',
        'Departemen Divisi Ritel',
        'Format penyajian Format standar',
        'Mata Uang IDR',
        'Dicetak Pada 30 Des 2026 08:15 UTC',
        'Halaman 1',
        'Total Pendapatan',
        'Laba Bersih',
    )->and(finPdfText('income-statement', ['fiscal_year_id' => $this->yearId, 'presentation' => 'psak118'], 'en'))->toContain(
        'Income Statement',
        'Comparison Year None',
        'Branch All Branches',
        'Department All Departments',
        'Presentation PSAK 118',
        'Printed At 30 Dec 2026 08:15 UTC',
    );
});

test('judul mengikuti jenis laporan', function (string $report, string $english, string $indonesian) {
    $filters = ['fiscal_year_id' => $this->yearId];
    $response = finPdfDownload($report, $filters)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toBe("attachment; filename={$report}-2026.pdf")
        ->and(docPdfText((string) $response->getContent()))->toContain($english)
        ->and(finPdfText($report, $filters, 'id'))->toContain($indonesian);
})->with([
    ['trial-balance', 'Trial Balance 2026', 'Laporan Neraca Saldo'],
    ['balance-sheet', 'Balance Sheet 2026', 'Laporan Neraca'],
    ['income-statement', 'Income Statement 2026', 'Laporan Laba Rugi'],
    ['cash-flow', 'Cash Flow 2026', 'Laporan Arus Kas'],
    ['comparative', 'Comparative Report 2026', 'Laporan Perbandingan'],
    ['profit-loss-by-department', 'P&L by Department 2026', 'Laba Rugi per Departemen'],
]);

test('angka mengikuti pengaturan regional dan minus ditulis di depan', function () {
    docPdfSetting('number_format_thousand', ',');
    docPdfSetting('number_format_decimal', '.');
    Setting::clearSharedCache();
    $filters = ['fiscal_year_id' => $this->yearId, 'branch_id' => $this->world['south']->id];

    expect(finPdfText('income-statement', $filters))->toContain('Net Income -3,250,000');

    docPdfSetting('number_format_hide_decimal', '1', 'boolean');
    Setting::clearSharedCache();

    expect(finPdfText('income-statement', ['fiscal_year_id' => $this->yearId]))
        ->toContain('41000 Penjualan Barang 4,500,001')
        ->not->toContain('4,500,000.75');
});

test('tanpa login 401 dan tanpa izin laporan 403', function (string $report) {
    $filters = ['fiscal_year_id' => $this->yearId];
    $others = array_values(array_diff(FIN_PDF_PERMISSIONS, [FIN_PDF_PERMISSIONS[$report]]));
    Sanctum::actingAs(createTestUserWithPermissions($others), ['*']);
    finPdfDownload($report, $filters)->assertForbidden()->assertJsonPath('error_code', 'permission.denied');

    app('auth')->forgetGuards();
    finPdfDownload($report, $filters)->assertUnauthorized();
})->with('financial reports');

test('filter yang tidak sah ditolak', function () {
    $foreign = ['fiscal_year_id' => $this->yearId, 'comparison_year_id' => $this->yearId, 'branch_id' => 999999];

    finPdfDownload('balance-sheet', $foreign)->assertUnprocessable()->assertJsonValidationErrors(['comparison_year_id', 'branch_id']);
    finPdfDownload('income-statement', ['fiscal_year_id' => $this->yearId, 'presentation' => 'ifrs', 'department_id' => 999999])
        ->assertUnprocessable()->assertJsonValidationErrors(['presentation', 'department_id']);
    foreach (array_keys(FIN_PDF_PERMISSIONS) as $report) {
        finPdfDownload($report, [])->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
    }
});

test('angka perusahaan lain tidak pernah tercetak', function (string $report) {
    $other = Company::factory()->create(['name' => 'PT Tetangga Contoh']);
    $otherBranch = Branch::factory()->create(['company_id' => $other->id]);
    finPdfPost($this->world['current'], '11100', '41000', '777777.00', $otherBranch, $this->world['retail']);
    $permissions = array_values(FIN_PDF_PERMISSIONS);
    $filters = ['fiscal_year_id' => $this->yearId];

    $own = finPdfText($report, $filters);
    expect($own)->toContain('PT Maju Contoh Bersama', ...finPdfExpectedRows($report, finPdfScreen($report, $filters)))
        ->not->toContain('777.777', '5.277.778', 'PT Tetangga Contoh');

    finPdfDownload($report, $filters, headers: ['X-Company-Id' => (string) $other->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    finPdfDownload($report, [...$filters, 'branch_id' => $otherBranch->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs(createCompanyUser($other, $permissions), ['*']);
    expect(finPdfText($report, $filters))->toContain('PT Tetangga Contoh', '777.777')
        ->not->toContain('PT Maju Contoh Bersama', '4.500.000', '4.500.001');
})->with('financial reports');

test('pengguna satu cabang hanya mendapat angka cabangnya', function (string $report) {
    ['north' => $north, 'south' => $south] = $this->world;
    $permissions = array_values(FIN_PDF_PERMISSIONS);
    $ownRows = finPdfExpectedRows($report, finPdfScreen($report, ['fiscal_year_id' => $this->yearId, 'branch_id' => $south->id]));
    $northRows = finPdfExpectedRows($report, finPdfScreen($report, ['fiscal_year_id' => $this->yearId, 'branch_id' => $north->id]));

    Sanctum::actingAs(CreatesBranchScopedUser::make($south->id, $permissions), ['*']);
    foreach ([[], ['branch_id' => $north->id]] as $branch) {
        expect(finPdfText($report, ['fiscal_year_id' => $this->yearId, ...$branch]))
            ->toContain('Branch Cabang Selatan', ...$ownRows)
            ->not->toContain('4.500.000', '4.500.001');
    }

    Sanctum::actingAs(CreatesBranchScopedUser::make($south->id, $permissions, ['view_all_branches']), ['*']);
    expect(finPdfText($report, ['fiscal_year_id' => $this->yearId, 'branch_id' => $north->id]))
        ->toContain('Branch Cabang Utara', ...$northRows);
})->with('financial reports');

test('departemen yang tidak muat dilanjutkan di halaman mendatar berikutnya', function () {
    foreach (range(1, 16) as $number) {
        $department = Department::factory()->create(['name' => sprintf('Unit Kerja %02d', $number)]);
        finPdfPost($this->world['current'], '11100', '41000', "{$number}000000.00", $this->world['north'], $department);
    }
    $filters = ['fiscal_year_id' => $this->yearId];
    $report = finPdfScreen('profit-loss-by-department', $filters)['report'];
    $pdf = (string) finPdfDownload('profit-loss-by-department', $filters)->assertOk()->getContent();
    $text = docPdfText($pdf);

    // 16 unit, dua divisi dari fixture, dan baris tanpa departemen.
    expect($report['departments'])->toHaveCount(19)
        ->and($pdf)->toContain(FIN_PDF_LANDSCAPE)
        ->and($text)->toContain('Without Department', ...array_column(array_slice($report['departments'], 0, -1), 'name'));

    preg_match_all('/Revenue - Departments (\d+)-(\d+) of 19/', $text, $panels, PREG_SET_ORDER);
    expect(count($panels))->toBeGreaterThan(1)
        ->and((int) $panels[0][1])->toBe(1)
        ->and((int) end($panels)[2])->toBe(19)
        ->and(substr_count($text, '41000 Penjualan Barang'))->toBe(count($panels));

    foreach ($panels as [, $from, $to]) {
        $keys = array_column(array_slice($report['departments'], $from - 1, $to - $from + 1), 'key');
        foreach (['Total Revenue' => 'revenue', 'Total Expense' => 'expense', 'Net Income' => 'net_income'] as $label => $key) {
            $cells = array_map(fn (string $department): string => finPdfDash($report['totals'][$key]['by_department'][$department]), $keys);
            expect($text)->toContain($label . ' ' . implode(' ', $cells) . ((int) $to === 19 ? ' ' . finPdfDash($report['totals'][$key]['total']) : ''));
        }
    }
});

test('nama akun panjang dilipat utuh dan judul kolom berulang di setiap halaman', function () {
    $name = 'Beban Pemeliharaan Gedung dan Peralatan Kantor Cabang untuk Kontrak Jangka Panjang Bersama Penyedia Jasa Kebersihan dan Keamanan';
    $coaId = $this->world['current']['accounts']['50000']->coa_version_id;
    $parentId = $this->world['current']['accounts']['50000']->id;
    foreach (range(1, 130) as $number) {
        Account::factory()->create([
            'coa_version_id' => $coaId, 'parent_id' => $parentId, 'level' => 2, 'type' => 'expense', 'normal_balance' => 'debit',
            'code' => (string) (53000 + $number), 'name' => $number === 7 ? $name : "Beban Operasional {$number}",
        ]);
    }
    $filters = ['fiscal_year_id' => $this->yearId];
    $pdf = (string) finPdfDownload('trial-balance', $filters)->assertOk()->getContent();
    $text = docPdfText($pdf);

    expect($pdf)->toContain(FIN_PDF_PORTRAIT)
        ->and($text)->toContain('Page 3', ...array_map(
            fn (int $number): string => (53000 + $number) . " Beban Operasional {$number} Expense - -",
            array_diff(range(1, 130), [7]),
        ))
        ->and(substr_count($text, 'Code Account Name Type Debit Credit'))->toBeGreaterThanOrEqual(preg_match_all('/Page \d+/', $text));
    foreach (explode(' ', $name) as $word) {
        expect($text)->toContain($word);
    }
});

test('kolom nama mendapat sisa lebar sehingga nama berukuran sedang tidak terlipat', function () {
    // Bila lebar kolom diabaikan Dompdf, kolom dibagi rata dan nama ini terlipat walau kertasnya masih lapang.
    $name = 'Beban Perjalanan Dinas Karyawan Kantor Pusat';
    $this->world['current']['accounts']['51000']->update(['name' => $name]);
    $pdf = (string) finPdfDownload('trial-balance', ['fiscal_year_id' => $this->yearId])->assertOk()->getContent();
    $line = '[(' . mb_convert_encoding($name, 'UTF-16BE', 'UTF-8') . ')] TJ';

    expect(collect(docPdfInflatedStreams($pdf))->contains(fn (string $stream): bool => str_contains($stream, $line)))->toBeTrue();
});

test('laporan yang terlalu besar ditolak dengan pesan yang jelas', function () {
    $coaId = $this->world['current']['accounts']['50000']->coa_version_id;
    $row = Account::factory()->make(['coa_version_id' => $coaId, 'type' => 'expense', 'normal_balance' => 'debit'])->getAttributes();
    foreach (array_chunk(range(1, 2100), 500) as $numbers) {
        Account::query()->insert(array_map(fn (int $number): array => [
            ...$row, 'ulid' => (string) Str::ulid(), 'code' => "X{$number}", 'name' => "Beban {$number}",
        ], $numbers));
    }

    finPdfDownload('trial-balance', ['fiscal_year_id' => $this->yearId], 'id')
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Laporan ini terlalu besar untuk PDF. Gunakan Ekspor untuk mengunduhnya sebagai berkas Excel.',
            'error_code' => 'report.pdf_too_large',
        ]);
});

test('tahun fiskal tanpa bagan akun tetap menghasilkan PDF kosong', function (string $report) {
    $year = FiscalYear::factory()->create(['name' => '2030', 'start_date' => '2030-01-01', 'end_date' => '2030-12-31']);

    expect(finPdfText($report, ['fiscal_year_id' => $year->id]))->toContain('Fiscal Year 2030');
})->with('financial reports');

test('arah kertas bawaan perender tetap potret', function () {
    $data = [
        'locale' => 'en',
        'branding' => app(CompanyBrandingResolver::class)->resolve(null),
        'document' => new FinancialReportDocument('Judul', '2026', [], null, [], 'portrait'),
    ];
    $renderer = app(BrandedPdfRenderer::class);

    expect($renderer->render('pdf.financial-report', $data))->toContain(FIN_PDF_PORTRAIT)
        ->and($renderer->render('pdf.financial-report', $data, 'landscape'))->toContain(FIN_PDF_LANDSCAPE);
});

test('pdf laba rugi per departemen hanya mencetak kolom departemen terpilih dengan total keseluruhan yang konsisten', function () {
    $filters = [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => [$this->world['retail']->id, 'none'],
    ];

    $enText = finPdfText('profit-loss-by-department', $filters, 'en');
    expect($enText)->toContain(
        'Department Divisi Ritel, Without Department',
        'Divisi Ritel',
        'Without Department',
        'Overall Total',
        '41000 Penjualan Barang 4.500.000,75 - 4.500.000,75',
        '42000 Pendapatan Jasa - - 2.000.000',
        'Total Revenue 4.500.000,75 - 6.500.000,75',
        'Total Expense 1.800.000,10 5.250.000 7.050.000,10',
        'Net Income 2.700.000,65 -5.250.000 -549.999,35',
    )->not->toContain('Divisi Proyek');

    $idText = finPdfText('profit-loss-by-department', $filters, 'id');
    expect($idText)->toContain(
        'Departemen Divisi Ritel, Tanpa Departemen',
        'Tanpa Departemen',
        'Total Keseluruhan',
    )->not->toContain('Divisi Proyek');
});

test('pdf laba rugi per departemen tanpa pilihan atau dengan array kosong tetap mencetak semua kolom', function () {
    $emptyFilters = ['fiscal_year_id' => $this->yearId, 'department_ids' => []];
    $screen = finPdfScreen('profit-loss-by-department', ['fiscal_year_id' => $this->yearId]);
    $expected = finPdfExpectedRows('profit-loss-by-department', $screen);
    $text = finPdfText('profit-loss-by-department', $emptyFilters);

    expect($text)->toContain(
        'Divisi Proyek',
        'Divisi Ritel',
        'Without Department',
        'Code Account Name Divisi Proyek Divisi Ritel Without Department Total',
        ...$expected,
    )->not->toContain('Overall Total');
});

test('pdf laba rugi per departemen menolak id departemen lintas perusahaan atau tidak valid dengan 422', function () {
    $otherCompany = Company::factory()->create(['name' => 'PT Tetangga Contoh']);
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherDept = Department::factory()->create(['name' => 'Divisi Tetangga']);
    finPdfPost($this->world['current'], '11100', '41000', '500000.00', $otherBranch, $otherDept, $otherCompany);

    $idleDept = Department::factory()->create(['name' => 'Divisi Kosong']);

    finPdfDownload('profit-loss-by-department', [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => [$otherDept->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['department_ids.0']);

    finPdfDownload('profit-loss-by-department', [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => [$idleDept->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['department_ids.0']);

    finPdfDownload('profit-loss-by-department', [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => [999999],
    ])->assertUnprocessable()->assertJsonValidationErrors(['department_ids.0']);

    finPdfDownload('profit-loss-by-department', [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => ['invalid'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['department_ids.0']);
});

test('pdf laba rugi per departemen melebihi batas 10000 sel mengembalikan 422 report.pdf_too_large dan lolos saat kolom dipersempit', function () {
    foreach (range(1, 8) as $number) {
        $department = Department::factory()->create(['name' => sprintf('Unit Batas %02d', $number)]);
        finPdfPost($this->world['current'], '11100', '41000', "{$number}00000.00", $this->world['north'], $department);
    }

    $coaId = $this->world['current']['accounts']['50000']->coa_version_id;
    $row = Account::factory()->make(['coa_version_id' => $coaId, 'type' => 'expense', 'normal_balance' => 'debit'])->getAttributes();
    foreach (array_chunk(range(1, 800), 400) as $numbers) {
        Account::query()->insert(array_map(fn (int $number): array => [
            ...$row, 'ulid' => (string) Str::ulid(), 'code' => "X{$number}", 'name' => "Beban {$number}",
        ], $numbers));
    }

    // 800+ akun x 14 kolom (kode, nama, 11 departemen, total) > 10.000 sel -> ditolak.
    finPdfDownload('profit-loss-by-department', ['fiscal_year_id' => $this->yearId], 'en')
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'This report is too large for a PDF. Use Export to download it as an Excel file.',
            'error_code' => 'report.pdf_too_large',
        ]);

    finPdfDownload('profit-loss-by-department', ['fiscal_year_id' => $this->yearId], 'id')
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Laporan ini terlalu besar untuk PDF. Gunakan Ekspor untuk mengunduhnya sebagai berkas Excel.',
            'error_code' => 'report.pdf_too_large',
        ]);

    // Memilih 2 departemen menurunkan jumlah sel (~800+ x 5 = ~4.000 sel <= 10.000) -> berhasil.
    finPdfDownload('profit-loss-by-department', [
        'fiscal_year_id' => $this->yearId,
        'department_ids' => [$this->world['retail']->id, $this->world['project']->id],
    ])->assertOk();
});
