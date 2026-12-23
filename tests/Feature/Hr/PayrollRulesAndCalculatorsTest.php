<?php

use App\Exceptions\ApiErrorException;
use App\Models\BpjsRateConfig;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollComponent;
use App\Models\Permission;
use App\Models\Pph21ProgressiveBracket;
use App\Models\Pph21PtkpConfig;
use App\Models\Pph21TerBracket;
use App\Services\Hr\BpjsCalculator;
use App\Services\Hr\Pph21TerCalculator;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\Pph21TerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Pengguna dengan permission baca & tulis payroll. Permission dibuat mandiri (firstOrCreate),
 * tidak bergantung pada PermissionSeeder.
 */
function payrollUser(bool $canEdit = true): void
{
    $names = ['hr_payroll'];

    if ($canEdit) {
        $names[] = 'hr_payroll.edit';
    }

    $user = createTestUserWithPermissions($names);
    Sanctum::actingAs($user, ['*']);
}

/**
 * Data tarif sumber kebenaran untuk tes, dimuat lewat seeder resmi (idempoten).
 */
function seedPayrollRules(): void
{
    (new Pph21TerSeeder)->run();
    (new BpjsRateSeeder)->run();
}

beforeEach(function () {
    seedPayrollRules();
});

// ---------------------------------------------------------------------------
// TER bulanan: kategori A/B/C, batas bawah, batas atas, lapisan tertinggi
// ---------------------------------------------------------------------------

test('TER A: batas atas lapisan pertama (5.400.000) masih 0% dan satu rupiah di atasnya 0,25%', function () {
    $calc = app(Pph21TerCalculator::class);

    $atBoundary = $calc->calculateMonthlyTer('5400000', 'TK/0', '2024-06-01');
    expect($atBoundary['pph21'])->toBe('0')
        ->and($atBoundary['ter_category'])->toBe('A');

    $above = $calc->calculateMonthlyTer('5400001', 'TK/0', '2024-06-01');
    expect($above['rate_percent'])->toBe('0.2500')
        ->and($above['pph21'])->toBe('13500');
});

test('TER A: gaji 10.000.000 = 2% = 200.000 (contoh resmi PMK 168/2023)', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'TK/0', '2024-06-01');

    expect($result['rate_percent'])->toBe('2.0000')
        ->and($result['pph21'])->toBe('200000');
});

test('TER A: lapisan tertinggi (di atas 1.400.000.000) = 34%', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('1400000001', 'TK/0', '2024-06-01');

    expect($result['rate_percent'])->toBe('34.0000')
        ->and($result['pph21'])->toBe('476000000');
});

test('TER B: gaji 10.000.000 memakai lapisan 1,5% (9.200.001 s.d. 10.750.000)', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'K/1', '2024-06-01');

    expect($result['ter_category'])->toBe('B')
        ->and($result['rate_percent'])->toBe('1.5000')
        ->and($result['pph21'])->toBe('150000');
});

test('TER C: gaji 10.000.000 memakai lapisan 1,5% (9.800.001 s.d. 10.950.000)', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'K/3', '2024-06-01');

    expect($result['ter_category'])->toBe('C')
        ->and($result['rate_percent'])->toBe('1.5000')
        ->and($result['pph21'])->toBe('150000');
});

test('TER C: lapisan tertinggi (di atas 1.419.000.000) = 34%', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('1419000001', 'K/3', '2024-06-01');

    expect($result['rate_percent'])->toBe('34.0000');
});

test('PTKP K/I/n dipetakan ke kategori TER sesuai status K/n', function () {
    $calc = app(Pph21TerCalculator::class);

    expect($calc->calculateMonthlyTer('10000000', 'K/I/0', '2024-06-01')['ter_category'])->toBe('A')
        ->and($calc->calculateMonthlyTer('10000000', 'K/I/3', '2024-06-01')['ter_category'])->toBe('C');
});

// ---------------------------------------------------------------------------
// gross vs gross_up (termasuk kasus lompat lapisan TER)
// ---------------------------------------------------------------------------

test('gross_up melintasi lompatan lapisan TER (45.603.001, 68.530.001, 479.550.001) konvergen dengan TER(gross+T) == T', function (string $gross) {
    $calc = app(Pph21TerCalculator::class);

    $result = $calc->calculateMonthlyTer($gross, 'TK/0', '2024-06-01', 'gross_up');
    $allowance = $result['tax_allowance'];

    expect($allowance)->toMatch('/^\d+$/')
        ->and($calc->calculateMonthlyTer(bcadd($gross, $allowance, 0), 'TK/0', '2024-06-01')['pph21'])->toBe($allowance);
})->with([
    'lompatan 45.603.001' => ['45603001'],
    'lompatan 68.530.001' => ['68530001'],
    'lompatan 479.550.001' => ['479550001'],
]);

test('gross_up pada lompatan lapisan TER konvergen ke titik tetap T = TER(gross + T)', function () {
    // Gross 9.650.000 berada di lapisan 1,75%, tetapi gross+T melewati 9.650.000 ke lapisan 2%.
    // Titik tetap yang benar dihitung manual: T = 196.938 (iterasi BCMath di luar kode).
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('9650000', 'TK/0', '2024-06-01', 'gross_up');

    expect($result['method'])->toBe('gross_up')
        ->and($result['tax_allowance'])->toBe('196938')
        ->and($result['pph21'])->toBe('196938');
});

test('gross_up memenuhi invariant T = TER(gross + T) pada gaji biasa', function () {
    $calc = app(Pph21TerCalculator::class);
    $result = $calc->calculateMonthlyTer('10000000', 'TK/0', '2024-06-01', 'gross_up');

    $check = $calc->calculateMonthlyTer(
        bcadd('10000000', $result['tax_allowance'], 0),
        'TK/0',
        '2024-06-01',
        'gross',
    );

    expect($check['pph21'])->toBe($result['tax_allowance']);
});

test('gross dan gross_up berbeda ketika tunjangan pajak diperlukan', function () {
    $calc = app(Pph21TerCalculator::class);

    $gross = $calc->calculateMonthlyTer('10000000', 'TK/0', '2024-06-01', 'gross');
    $grossUp = $calc->calculateMonthlyTer('10000000', 'TK/0', '2024-06-01', 'gross_up');

    expect($gross['tax_allowance'])->toBe('0')
        ->and($grossUp['tax_allowance'])->toBeGreaterThan('0')
        ->and($grossUp['pph21'])->not->toBe($gross['pph21']);
});

test('metode tidak dikenal ditolak 422 pph21.method_invalid', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'TK/0', '2024-06-01', 'bogus'))
        ->toThrow(ApiErrorException::class);
});

// ---------------------------------------------------------------------------
// Desember Pasal 17
// ---------------------------------------------------------------------------

test('Desember: biaya jabatan dibatasi cap bulanan lalu cap tahunan', function () {
    // Bruto setahun 120.000.000 -> 5% = 6.000.000, cap 12 bulan x 500.000 = 6.000.000 (sama).
    // Bruto setahun 200.000.000 -> 5% = 10.000.000, dibatasi cap tahunan 6.000.000.
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '200000000', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    expect($result['biaya_jabatan'])->toBe('6000000');
});

test('Desember: biaya jabatan dibatasi cap bulanan saat bekerja kurang dari 12 bulan', function () {
    // 3 bulan x 500.000 = 1.500.000 (cap bulanan lebih kecil dari 5% bruto 60.000.000 = 3.000.000).
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 3, 'TK/0', '2024-12-01',
    );

    expect($result['biaya_jabatan'])->toBe('1500000');
});

test('Desember: PKP dibulatkan ke bawah ke ribuan penuh (Pasal 17 ayat 4)', function () {
    // Bruto 60.000.999; BJ = min(5% = 3.000.049, cap 12 x 500.000 = 6.000.000, cap tahunan 6.000.000) = 3.000.049
    // Neto = 60.000.999 - 3.000.049 = 57.000.950; PTKP TK/0 = 54.000.000
    // PKP mentah = 3.000.950 -> dibulatkan ke bawah ribuan = 3.000.000 (bukan 3.000.950)
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000999', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    expect($result['biaya_jabatan'])->toBe('3000049')
        ->and($result['net_annual_income'])->toBe('57000950')
        ->and($result['pkp'])->toBe('3000000');
});

test('Desember: kurang potong menghasilkan december_pph21 positif', function () {
    // PKP 3.950.000 -> 5% = 197.500; sudah dipotong 0 -> kurang potong 197.500
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    expect((int) $result['december_pph21'])->toBeGreaterThan(0);
});

test('Desember: lebih potong menghasilkan december_pph21 negatif (restitusi)', function () {
    // Sudah dipotong 500.000 melebihi pajak setahun -> december_pph21 negatif
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '500000', 12, 'TK/0', '2024-12-01',
    );

    expect((int) $result['december_pph21'])->toBeLessThan(0);
});

test('Desember: PKP nol saat neto di bawah PTKP', function () {
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '30000000', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    expect($result['pkp'])->toBe('0')
        ->and($result['annual_tax'])->toBe('0');
});

test('Desember: iuran JHT/JP karyawan mengurangi neto', function () {
    $calc = app(Pph21TerCalculator::class);

    $without = $calc->calculateDecemberAnnualization('100000000', '0', '0', 12, 'TK/0', '2024-12-01');
    $with = $calc->calculateDecemberAnnualization('100000000', '3000000', '0', 12, 'TK/0', '2024-12-01');

    expect((int) $with['net_annual_income'])->toBeLessThan((int) $without['net_annual_income']);
});

test('Desember: gross_up konvergen dan december_pph21 sama dengan T', function () {
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '80000000', '0', '0', 12, 'TK/0', '2024-12-01', 'gross_up',
    );

    expect($result['method'])->toBe('gross_up')
        ->and($result['tax_allowance'])->toBeGreaterThan('0')
        ->and($result['december_pph21'])->toBe($result['tax_allowance']);
});

test('Desember: months_worked di luar 1..12 ditolak 422', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 13, 'TK/0', '2024-12-01',
    ))->toThrow(ApiErrorException::class);
});

// ---------------------------------------------------------------------------
// BPJS
// ---------------------------------------------------------------------------

test('BPJS JKN: iuran perusahaan 4% dibatasi plafon 12.000.000', function () {
    $result = app(BpjsCalculator::class)->calculate('20000000', '2024-06-01', ['jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false]);

    $jkn = collect($result['programs'])->firstWhere('program', 'jkn');

    // Dasar 12.000.000: perusahaan 4% = 480.000; karyawan 1% = 120.000
    expect($jkn['wage_base'])->toBe('12000000.00')
        ->and($jkn['employer_amount'])->toBe('480000')
        ->and($jkn['employee_amount'])->toBe('120000');
});

test('BPJS JP: dibatasi plafon 10.547.400 (data-driven)', function () {
    $result = app(BpjsCalculator::class)->calculate('15000000', '2024-06-01', ['jkn' => false, 'jht' => false, 'jkm' => false, 'jkk' => false]);

    $jp = collect($result['programs'])->firstWhere('program', 'jp');

    expect($jp['wage_base'])->toBe('10547400.00')
        ->and($jp['employer_amount'])->toBe('210948');
});

test('BPJS JP: plafon mengikuti tanggal berlaku, naik menjadi 11.086.300 sejak 1 Maret 2026', function (string $date, string $cap, string $employee) {
    $result = app(BpjsCalculator::class)->calculate('15000000', $date, ['jkn' => false, 'jht' => false, 'jkm' => false, 'jkk' => false]);

    $jp = collect($result['programs'])->firstWhere('program', 'jp');

    expect($jp['wage_base'])->toBe($cap)
        ->and($jp['employee_amount'])->toBe($employee);
})->with([
    'payroll Februari 2026' => ['2026-02-28', '10547400.00', '105474'],
    'payroll Maret 2026' => ['2026-03-31', '11086300.00', '110863'],
]);

test('BPJS JHT: tanpa plafon, karyawan 2% dari bruto', function () {
    $result = app(BpjsCalculator::class)->calculate('15000000', '2024-06-01', ['jkn' => false, 'jp' => false, 'jkm' => false, 'jkk' => false]);

    $jht = collect($result['programs'])->firstWhere('program', 'jht');

    expect($jht['wage_base'])->toBe('15000000')
        ->and($jht['employee_amount'])->toBe('300000');
});

test('BPJS: JKK sesuai grup risiko (kelima tingkat) memakai tarif yang benar', function (string $group, string $rate) {
    $result = app(BpjsCalculator::class)->calculate(
        '10000000',
        '2024-06-01',
        ['jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false],
        $group,
    );

    $jkk = collect($result['programs'])->firstWhere('program', $group);

    expect($jkk['employer_rate_percent'])->toBe($rate)
        ->and($jkk['employee_amount'])->toBe('0');
})->with([
    ['jkk_very_low', '0.2400'],
    ['jkk_low', '0.5400'],
    ['jkk_medium', '0.8900'],
    ['jkk_high', '1.2700'],
    ['jkk_very_high', '1.7400'],
]);

test('BPJS: taxable_employer_benefit = JKN + JKK + JKM dan deductible_employee = JHT + JP', function () {
    $result = app(BpjsCalculator::class)->calculate('10000000', '2024-06-01', [], 'jkk_low');

    // Perusahaan: JKN 4% x 10jt = 400.000; JKM 0,3% = 30.000; JKK 0,54% = 54.000; JHT 3,7% = 370.000 (tidak kena pajak)
    // Karyawan: JHT 2% = 200.000; JP 1% = 100.000 (dapat dikurangkan)
    expect($result['taxable_employer_benefit'])->toBe('484000')
        ->and($result['deductible_employee_contribution'])->toBe('300000');
});

test('BPJS: peserta yang dinonaktifkan tidak menghasilkan iuran', function () {
    $result = app(BpjsCalculator::class)->calculate('10000000', '2024-06-01', [
        'jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false,
    ]);

    expect($result['programs'])->toBe([])
        ->and($result['taxable_employer_benefit'])->toBe('0')
        ->and($result['deductible_employee_contribution'])->toBe('0');
});

test('BPJS fail-closed: tanggal tanpa konfigurasi tarif menghasilkan 422 bpjs.rate_config_missing', function () {
    expect(fn () => app(BpjsCalculator::class)->calculate('10000000', '2010-01-01'))
        ->toThrow(ApiErrorException::class);
});

test('BPJS: JKK tanpa grup risiko valid ditolak 422', function () {
    expect(fn () => app(BpjsCalculator::class)->calculate('10000000', '2024-06-01', ['jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false], null))
        ->toThrow(ApiErrorException::class);
});

test('fail-closed TER: tanggal tanpa tabel TER menghasilkan 422 pph21.ter_bracket_missing', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'TK/0', '2010-01-01'))
        ->toThrow(ApiErrorException::class);
});

// ---------------------------------------------------------------------------
// CRUD API + validasi 422
// ---------------------------------------------------------------------------

test('CRUD komponen gaji: create, show, update, delete via ULID', function () {
    payrollUser();

    $created = postJson('/api/payroll-components', [
        'code' => 'TEST_ALLOWANCE',
        'name' => 'Tunjangan Uji',
        'type' => 'earning',
        'calculation_type' => 'fixed',
    ])->assertCreated()->json();

    $ulid = $created['data']['ulid'];
    expect($ulid)->toHaveLength(26);

    getJson("/api/payroll-components/{$ulid}")->assertOk()->assertJsonPath('data.code', 'TEST_ALLOWANCE');

    putJson("/api/payroll-components/{$ulid}", ['name' => 'Tunjangan Uji 2'])
        ->assertOk()->assertJsonPath('data.name', 'Tunjangan Uji 2');

    deleteJson("/api/payroll-components/{$ulid}")->assertNoContent();
});

test('CRUD komponen gaji: kode duplikat ditolak 422', function () {
    payrollUser();
    PayrollComponent::query()->create([
        'code' => 'DUP_CODE',
        'name' => 'Duplikat Awal',
        'type' => 'earning',
        'calculation_type' => 'fixed',
    ]);

    postJson('/api/payroll-components', [
        'code' => 'DUP_CODE', 'name' => 'X', 'type' => 'earning', 'calculation_type' => 'fixed',
    ])->assertUnprocessable()->assertJsonValidationErrors(['code']);
});

test('CRUD tarif TER: rentang overlap pada kategori sama ditolak 422 payroll.effective_range_overlap', function () {
    payrollUser();

    // Baris seed TER A sudah aktif sejak 2024-01-01 tanpa batas akhir -> tanggal baru di dalamnya bertabrakan.
    postJson('/api/pph21-ter-brackets', [
        'category' => 'A',
        'gross_from' => '99000000',
        'gross_to' => '100000000',
        'rate_percent' => '20',
        'effective_from' => '2025-06-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
});

test('CRUD tarif TER: effective_to sebelum effective_from ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'A',
        'gross_from' => '99000000',
        'gross_to' => '100000000',
        'rate_percent' => '20',
        'effective_from' => '2030-06-01',
        'effective_to' => '2030-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
});

test('CRUD tarif TER: dua lapisan nominal berdampingan pada effective_from sama lulus 201', function () {
    payrollUser();

    // Rentang tanggal 2019 berada sebelum seed (2024-01-01) sehingga tes ini mandiri dari data seed.
    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '0',
        'gross_to' => '5400000',
        'rate_percent' => '0',
        'effective_from' => '2019-03-01',
        'effective_to' => '2019-12-31',
    ])->assertCreated();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '5400000',
        'gross_to' => '5650000',
        'rate_percent' => '0.25',
        'effective_from' => '2019-03-01',
        'effective_to' => '2019-12-31',
    ])->assertCreated();
});

test('CRUD tarif TER: rentang nominal tumpang tindih pada effective_from sama ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '89000000',
        'gross_to' => '103000000',
        'rate_percent' => '24',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-06-30',
    ])->assertCreated();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '99000000',
        'gross_to' => '100000000',
        'rate_percent' => '20',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-06-30',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
});

test('CRUD tarif TER: PUT effective_to pada baris seeded diterima 200', function () {
    payrollUser();

    $seeded = Pph21TerBracket::query()
        ->where('category', 'A')->where('gross_from', '5400000')->firstOrFail();

    putJson("/api/pph21-ter-brackets/{$seeded->ulid}", [
        'effective_to' => '2099-12-31',
    ])->assertOk();
});

test('CRUD tarif TER: gross_to tidak lebih besar dari gross_from ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '5000000',
        'gross_to' => '4000000',
        'rate_percent' => '2',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['gross_to']);
});

test('CRUD BPJS: tarif tumpang tindih pada program sama ditolak 422', function () {
    payrollUser();

    postJson('/api/bpjs-rate-configs', [
        'program' => 'jkn',
        'name' => 'Duplikat',
        'employer_rate_percent' => '4',
        'employee_rate_percent' => '1',
        'employer_is_taxable_object' => true,
        'employee_is_tax_deductible' => false,
        'effective_from' => '2025-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
});

test('CRUD BPJS: program di luar daftar ditolak 422', function () {
    payrollUser();

    postJson('/api/bpjs-rate-configs', [
        'program' => 'bogus',
        'name' => 'X',
        'employer_rate_percent' => '1',
        'employee_rate_percent' => '0',
        'employer_is_taxable_object' => true,
        'employee_is_tax_deductible' => false,
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['program']);
});

test('CRUD tarif: array pada program/category ditolak 422 (bukan 500)', function () {
    payrollUser();

    postJson('/api/bpjs-rate-configs', [
        'program' => ['jkn'],
        'name' => 'X',
        'employer_rate_percent' => '1',
        'employee_rate_percent' => '0',
        'employer_is_taxable_object' => true,
        'employee_is_tax_deductible' => false,
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['program']);

    postJson('/api/pph21-ter-brackets', [
        'category' => ['A'],
        'gross_from' => '0',
        'gross_to' => '100',
        'rate_percent' => '1',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['category']);
});

test('CRUD tarif: tanggal malformed dan notasi ilmiah ditolak 422 (bukan 500)', function () {
    payrollUser();

    postJson('/api/pph21-ter-brackets', [
        'category' => 'C',
        'gross_from' => '0',
        'gross_to' => '1e5',
        'rate_percent' => '1',
        'effective_from' => 'not-a-date',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from', 'gross_to']);
});

test('CRUD tarif: PUT parsial yang melanggar rentang atau overlap ditolak 422', function () {
    payrollUser();

    $seeded = Pph21TerBracket::query()
        ->where('category', 'A')->where('gross_from', '5400000')->firstOrFail();

    // Hanya effective_to yang dikirim, dan nilainya lebih awal dari effective_from tersimpan.
    putJson("/api/pph21-ter-brackets/{$seeded->ulid}", [
        'effective_to' => '2020-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);

    // Hanya gross_to yang dikirim, lebih kecil dari gross_from tersimpan.
    putJson("/api/pph21-ter-brackets/{$seeded->ulid}", [
        'gross_to' => '100',
    ])->assertUnprocessable()->assertJsonValidationErrors(['gross_to']);
});

test('CRUD PTKP: kode di luar 12 kode PTKP resmi ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-ptkp-configs', [
        'ptkp_code' => 'XX/9',
        'ter_category' => 'A',
        'annual_ptkp_amount' => '54000000',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['ptkp_code']);
});

test('preview-tax: query/payload non-scalar tidak menyebabkan 500 (ditolak 422)', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly',
        'as_of_date' => '2024-06-01',
        'ptkp_code' => ['TK/0'],
        'taxable_gross' => '10000000',
    ])->assertUnprocessable()->assertJsonValidationErrors(['ptkp_code']);
});

test('preview-tax: mode monthly mengembalikan PPh 21 TER tanpa menulis ke database', function () {
    payrollUser();

    $before = Pph21TerBracket::query()->count();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly',
        'as_of_date' => '2024-06-01',
        'ptkp_code' => 'TK/0',
        'taxable_gross' => '10000000',
    ])->assertOk()
        ->assertJsonPath('mode', 'monthly')
        ->assertJsonPath('pph21.pph21', '200000');

    expect(Pph21TerBracket::query()->count())->toBe($before);
});

test('preview-tax: mode december menghitung rekonsiliasi Desember', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'december',
        'as_of_date' => '2024-12-01',
        'ptkp_code' => 'TK/0',
        'ytd_taxable_gross' => '60000000',
        'ytd_employee_jht_jp' => '0',
        'ytd_pph21_paid' => '0',
        'months_worked' => 12,
    ])->assertOk()
        ->assertJsonPath('mode', 'december')
        ->assertJsonPath('pph21.pkp', '3000000');
});

test('preview-tax tanpa permission hr_payroll ditolak 403', function () {
    $user = createTestUserWithPermissions([]);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly', 'as_of_date' => '2024-06-01', 'ptkp_code' => 'TK/0', 'taxable_gross' => '1',
    ])->assertForbidden();
});

test('tulis tanpa permission hr_payroll.edit ditolak 403 (baca tetap diizinkan)', function () {
    payrollUser(canEdit: false);

    getJson('/api/payroll-components')->assertOk();

    postJson('/api/payroll-components', [
        'code' => 'NO_EDIT', 'name' => 'X', 'type' => 'earning', 'calculation_type' => 'fixed',
    ])->assertForbidden();
});

// ---------------------------------------------------------------------------
// Idempotensi seeder
// ---------------------------------------------------------------------------

test('PayrollComponentSeeder idempoten: jalan dua kali tidak menggandakan komponen', function () {
    (new PayrollComponentSeeder)->run();
    $first = PayrollComponent::query()->count();

    (new PayrollComponentSeeder)->run();

    expect(PayrollComponent::query()->count())->toBe($first)
        ->and(PayrollComponent::query()->where('code', 'BASIC_SALARY')->exists())->toBeTrue();
});

test('Pph21TerSeeder idempoten dan memuat 44/40/41 lapisan TER serta 12 PTKP', function () {
    // beforeEach sudah menjalankan seeder sekali; jalankan lagi untuk uji idempoten.
    (new Pph21TerSeeder)->run();

    expect(Pph21TerBracket::query()->where('category', 'A')->count())->toBe(44)
        ->and(Pph21TerBracket::query()->where('category', 'B')->count())->toBe(40)
        ->and(Pph21TerBracket::query()->where('category', 'C')->count())->toBe(41)
        ->and(Pph21PtkpConfig::query()->count())->toBe(12)
        ->and(Pph21ProgressiveBracket::query()->count())->toBe(5);
});

test('BpjsRateSeeder idempoten: jalan dua kali tidak menggandakan tarif', function () {
    (new BpjsRateSeeder)->run();

    // Plafon JP 2026 adalah baris baru; baris lama tetap ada dan hanya berakhir sehari sebelumnya.
    expect(BpjsRateConfig::query()->count())->toBe(10)
        ->and(BpjsRateConfig::query()->where('program', 'jp')->orderBy('effective_from')->get()
            ->map(fn (BpjsRateConfig $rate): array => [
                $rate->wage_cap,
                $rate->effective_from->toDateString(),
                $rate->effective_to?->toDateString(),
            ])->all())->toBe([
                ['10547400.00', '2024-01-01', '2026-02-28'],
                ['11086300.00', '2026-03-01', null],
            ]);
});

test('BpjsRateSeeder menambah plafon JP 2026 pada tarif lama yang masih terbuka tanpa mengubah plafonnya', function () {
    BpjsRateConfig::query()->where('program', 'jp')->where('effective_from', '2026-03-01')->delete();
    $old = BpjsRateConfig::query()->where('program', 'jp')->sole();
    $old->update(['effective_to' => null]);

    (new BpjsRateSeeder)->run();

    expect($old->refresh()->wage_cap)->toBe('10547400.00')
        ->and($old->effective_from->toDateString())->toBe('2024-01-01')
        ->and(BpjsRateConfig::query()->where('program', 'jp')->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// Cakupan CRUD: index (filter & per_page), show, update parsial/penuh, destroy
// ---------------------------------------------------------------------------

test('CRUD komponen gaji: index memfilter type dan mengabaikan filter non-string', function () {
    payrollUser();

    PayrollComponent::query()->create([
        'code' => 'FILTER_EARN', 'name' => 'Pendapatan Uji', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);
    PayrollComponent::query()->create([
        'code' => 'FILTER_DED', 'name' => 'Potongan Uji', 'type' => 'deduction', 'calculation_type' => 'fixed',
    ]);

    getJson('/api/payroll-components?type=deduction')
        ->assertOk()
        ->assertJsonFragment(['code' => 'FILTER_DED'])
        ->assertJsonMissing(['code' => 'FILTER_EARN']);

    // Array pada query string tidak boleh memicu 500; filter diabaikan.
    getJson('/api/payroll-components?type[]=deduction')->assertOk();
});

test('CRUD komponen gaji: PUT parsial hanya mengubah field yang dikirim', function () {
    payrollUser();

    $component = PayrollComponent::query()->create([
        'code' => 'PARTIAL_UPD', 'name' => 'Asli', 'type' => 'earning', 'calculation_type' => 'fixed', 'sort_order' => 7,
    ]);

    putJson("/api/payroll-components/{$component->ulid}", ['name' => 'Diubah'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Diubah');

    $component->refresh();

    expect($component->code)->toBe('PARTIAL_UPD')
        ->and($component->sort_order)->toBe(7)
        ->and($component->type)->toBe('earning');
});

test('CRUD komponen gaji: kode yang sama pada PUT diabaikan untuk baris itu sendiri (lulus 200)', function () {
    payrollUser();

    $component = PayrollComponent::query()->create([
        'code' => 'SELF_CODE', 'name' => 'Diri Sendiri', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    putJson("/api/payroll-components/{$component->ulid}", ['code' => 'SELF_CODE', 'name' => 'Tetap'])
        ->assertOk();
});

test('CRUD komponen gaji: tipe dan calculation_type di luar daftar ditolak 422', function () {
    payrollUser();

    postJson('/api/payroll-components', [
        'code' => 'BAD_TYPE', 'name' => 'X', 'type' => 'bogus', 'calculation_type' => 'nope',
    ])->assertUnprocessable()->assertJsonValidationErrors(['type', 'calculation_type']);
});

test('CRUD komponen gaji: destroy mengembalikan 204 dan menghapus baris', function () {
    payrollUser();

    $component = PayrollComponent::query()->create([
        'code' => 'TO_DELETE', 'name' => 'Hapus', 'type' => 'benefit_in_kind', 'calculation_type' => 'manual',
    ]);

    deleteJson("/api/payroll-components/{$component->ulid}")->assertNoContent();

    expect(PayrollComponent::query()->whereKey($component->id)->exists())->toBeFalse();
});

test('CRUD komponen gaji: show menerima ULID; id numerik diterima selama fallback transisi aktif', function () {
    payrollUser();

    $component = PayrollComponent::query()->create([
        'code' => 'ULID_ONLY', 'name' => 'Hanya ULID', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    getJson("/api/payroll-components/{$component->ulid}")->assertOk();

    // Transisi #817: fallback numerik aktif secara default (config ulid.numeric_route_fallback).
    getJson("/api/payroll-components/{$component->id}")->assertOk();
});

test('CRUD komponen gaji: show menolak id numerik saat fallback transisi dimatikan (404)', function () {
    payrollUser();
    config(['ulid.numeric_route_fallback' => false]);

    $component = PayrollComponent::query()->create([
        'code' => 'ULID_STRICT', 'name' => 'Mode Ketat', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    getJson("/api/payroll-components/{$component->id}")->assertNotFound();
    getJson("/api/payroll-components/{$component->ulid}")->assertOk();
    getJson('/api/payroll-components/bukan-ulid')->assertNotFound();
});

test('CRUD komponen salary: store, index filter employee_id, show, update, dan destroy', function () {
    payrollUser();

    $employee = Employee::factory()->create();
    $otherEmployee = Employee::factory()->create();
    $component = PayrollComponent::query()->create([
        'code' => 'SAL_BASIC', 'name' => 'Gaji Pokok Uji', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    $created = postJson('/api/employee-salary-components', [
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => '5000000.50',
        'effective_from' => '2025-01-01',
        'notes' => 'Catatan uji',
    ])->assertCreated()->assertJsonPath('data.amount', '5000000.50')->json();

    $ulid = $created['data']['ulid'];

    getJson("/api/employee-salary-components?employee_id={$employee->id}")
        ->assertOk()
        ->assertJsonFragment(['ulid' => $ulid]);

    getJson("/api/employee-salary-components?employee_id={$otherEmployee->id}")
        ->assertOk()
        ->assertJsonMissing(['ulid' => $ulid]);

    // employee_id non-numerik/array diabaikan (tidak 500).
    getJson('/api/employee-salary-components?employee_id[]=1')->assertOk();
    getJson('/api/employee-salary-components?employee_id=abc')->assertOk();

    getJson("/api/employee-salary-components/{$ulid}")->assertOk();

    putJson("/api/employee-salary-components/{$ulid}", ['amount' => '6000000'])
        ->assertOk()
        ->assertJsonPath('data.amount', '6000000.00');

    deleteJson("/api/employee-salary-components/{$ulid}")->assertNoContent();
});

test('CRUD komponen salary: rentang nilai overlap untuk karyawan & komponen sama ditolak 422', function () {
    payrollUser();

    $employee = Employee::factory()->create();
    $component = PayrollComponent::query()->create([
        'code' => 'SAL_OVERLAP', 'name' => 'Tunjangan Overlap', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    postJson('/api/employee-salary-components', [
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => '1000000',
        'effective_from' => '2025-01-01',
    ])->assertCreated();

    postJson('/api/employee-salary-components', [
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => '2000000',
        'effective_from' => '2025-06-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
});

test('CRUD komponen salary: PUT effective_to lebih awal dari effective_from ditolak 422', function () {
    payrollUser();

    $employee = Employee::factory()->create();
    $component = PayrollComponent::query()->create([
        'code' => 'SAL_EFF', 'name' => 'Efektif', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    $row = EmployeeSalaryComponent::query()->create([
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => '1000000',
        'effective_from' => '2025-03-01',
    ]);

    putJson("/api/employee-salary-components/{$row->ulid}", ['effective_to' => '2025-01-01'])
        ->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
});

test('CRUD komponen salary: amount dengan notasi ilmiah atau melebihi skala ditolak 422', function () {
    payrollUser();

    $employee = Employee::factory()->create();
    $component = PayrollComponent::query()->create([
        'code' => 'SAL_AMT', 'name' => 'Nominal', 'type' => 'earning', 'calculation_type' => 'fixed',
    ]);

    postJson('/api/employee-salary-components', [
        'employee_id' => $employee->id,
        'payroll_component_id' => $component->id,
        'amount' => '1e5',
        'effective_from' => '2025-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
});

test('CRUD TER: index memfilter kategori dan mengabaikan kategori di luar A/B/C', function () {
    payrollUser();

    getJson('/api/pph21-ter-brackets?category=B')
        ->assertOk()
        ->assertJsonFragment(['category' => 'B'])
        ->assertJsonMissing(['category' => 'A']);

    getJson('/api/pph21-ter-brackets?category=ZZ')->assertOk();
});

test('CRUD TER: show, PUT penuh, dan destroy dengan ULID', function () {
    payrollUser();

    $row = Pph21TerBracket::query()->create([
        'category' => 'C',
        'gross_from' => '2000000000',
        'gross_to' => '2500000000',
        'rate_percent' => '34',
        'effective_from' => '2019-05-01',
        'effective_to' => '2019-05-31',
    ]);

    getJson("/api/pph21-ter-brackets/{$row->ulid}")->assertOk()->assertJsonPath('data.category', 'C');

    putJson("/api/pph21-ter-brackets/{$row->ulid}", [
        'category' => 'C',
        'gross_from' => '2000000000',
        'gross_to' => '2600000000',
        'rate_percent' => '34',
        'effective_from' => '2019-05-01',
        'effective_to' => '2019-06-30',
    ])->assertOk()->assertJsonPath('data.gross_to', '2600000000.00');

    expect($row->fresh()->effective_to->format('Y-m-d'))->toBe('2019-06-30');

    deleteJson("/api/pph21-ter-brackets/{$row->ulid}")->assertNoContent();
});

test('CRUD TER: PUT yang mengosongkan effective_to (null) diterima 200 setelah seed kategori dibersihkan', function () {
    payrollUser();

    // Baris seed berlaku tanpa batas akhir sejak 2024; PUT null pada baris lain akan bertabrakan
    // secara 2D dengan seed. Kosongkan kategori B di dalam tes ini agar tes mandiri.
    Pph21TerBracket::query()->where('category', 'B')->delete();

    $row = Pph21TerBracket::query()->create([
        'category' => 'B',
        'gross_from' => '3000000000',
        'gross_to' => '3500000000',
        'rate_percent' => '34',
        'effective_from' => '2018-01-01',
        'effective_to' => '2018-12-31',
    ]);

    putJson("/api/pph21-ter-brackets/{$row->ulid}", ['effective_to' => null])->assertOk();

    expect($row->fresh()->effective_to)->toBeNull();
});

test('CRUD progresif: index mengembalikan struktur paginasi dan show ULID', function () {
    payrollUser();

    getJson('/api/pph21-progressive-brackets')->assertOk()->assertJsonStructure(['data', 'links', 'meta']);

    $seeded = Pph21ProgressiveBracket::query()->where('taxable_from', '250000000')->firstOrFail();

    getJson("/api/pph21-progressive-brackets/{$seeded->ulid}")
        ->assertOk()
        ->assertJsonPath('data.rate_percent', '25.0000');
});

test('CRUD progresif: lapisan berdampingan pada effective_from sama lulus 201', function () {
    payrollUser();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '1000000000',
        'taxable_to' => '2000000000',
        'rate_percent' => '31',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-12-31',
    ])->assertCreated();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '2000000000',
        'taxable_to' => '3000000000',
        'rate_percent' => '32',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-12-31',
    ])->assertCreated();
});

test('CRUD progresif: rentang nominal yang tumpang tindih pada effective_from sama ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '1000000000',
        'taxable_to' => '2000000000',
        'rate_percent' => '31',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-12-31',
    ])->assertCreated();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '1500000000',
        'taxable_to' => '2500000000',
        'rate_percent' => '32',
        'effective_from' => '2019-01-01',
        'effective_to' => '2019-12-31',
    ])->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
});

test('CRUD progresif: taxable_to tanpa batas (null) pada lapisan terakhir diterima 201', function () {
    payrollUser();

    // Lapisan progresif global: seed (berlaku tanpa batas sejak 2024) akan overlap secara sah dengan
    // rentang open-ended mana pun. Kosongkan seed agar tes ini mandiri.
    Pph21ProgressiveBracket::query()->delete();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '9000000000',
        'taxable_to' => null,
        'rate_percent' => '35',
        'effective_from' => '2017-01-01',
    ])->assertCreated();
});

test('CRUD progresif: taxable_to tidak lebih besar dari taxable_from ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-progressive-brackets', [
        'taxable_from' => '5000000',
        'taxable_to' => '4000000',
        'rate_percent' => '5',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['taxable_to']);
});

test('CRUD progresif: PUT parsial dengan effective_to null dan destroy', function () {
    payrollUser();

    // Seed progresif berlaku tanpa batas sejak 2024; PUT null akan overlap secara sah. Kosongkan dulu.
    Pph21ProgressiveBracket::query()->delete();

    $row = Pph21ProgressiveBracket::query()->create([
        'taxable_from' => '700000000',
        'taxable_to' => '800000000',
        'rate_percent' => '31',
        'effective_from' => '2016-01-01',
        'effective_to' => '2016-12-31',
    ]);

    putJson("/api/pph21-progressive-brackets/{$row->ulid}", ['effective_to' => null])
        ->assertOk();

    expect($row->fresh()->effective_to)->toBeNull();

    deleteJson("/api/pph21-progressive-brackets/{$row->ulid}")->assertNoContent();
});

test('CRUD PTKP: index filter ptkp_code, show, PUT penuh, dan destroy', function () {
    payrollUser();

    getJson('/api/pph21-ptkp-configs?ptkp_code=TK%2F0')
        ->assertOk()
        ->assertJsonFragment(['ptkp_code' => 'TK/0'])
        ->assertJsonMissing(['ptkp_code' => 'K/3']);

    $row = Pph21PtkpConfig::query()->create([
        'ptkp_code' => 'TK/3',
        'ter_category' => 'B',
        'annual_ptkp_amount' => '67500000.00',
        'biaya_jabatan_rate_percent' => '5.0000',
        'biaya_jabatan_monthly_cap' => '500000.00',
        'biaya_jabatan_annual_cap' => '6000000.00',
        'effective_from' => '2015-01-01',
        'effective_to' => '2015-12-31',
    ]);

    getJson("/api/pph21-ptkp-configs/{$row->ulid}")->assertOk()->assertJsonPath('data.ptkp_code', 'TK/3');

    // Seed TK/3 berlaku tanpa batas sejak 2024; PUT dengan effective_to null sah-sah overlap.
    // Kosongkan kode TK/3 dari seed agar tes mandiri (tidak bergantung pada data seed).
    Pph21PtkpConfig::query()->where('ptkp_code', 'TK/3')->where('id', '!=', $row->id)->delete();

    putJson("/api/pph21-ptkp-configs/{$row->ulid}", [
        'ptkp_code' => 'TK/3',
        'ter_category' => 'B',
        'annual_ptkp_amount' => '70000000',
        'effective_from' => '2015-01-01',
        'effective_to' => null,
    ])->assertOk()->assertJsonPath('data.annual_ptkp_amount', '70000000.00');

    deleteJson("/api/pph21-ptkp-configs/{$row->ulid}")->assertNoContent();
});

test('CRUD PTKP: biaya jabatan dan kategori TER di luar daftar ditolak 422', function () {
    payrollUser();

    postJson('/api/pph21-ptkp-configs', [
        'ptkp_code' => 'TK/0',
        'ter_category' => 'Z',
        'annual_ptkp_amount' => '54000000',
        'biaya_jabatan_rate_percent' => '150',
        'biaya_jabatan_monthly_cap' => '1e6',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['ter_category', 'biaya_jabatan_rate_percent', 'biaya_jabatan_monthly_cap']);
});

test('CRUD BPJS: index filter program, show, update parsial, dan destroy', function () {
    payrollUser();

    getJson('/api/bpjs-rate-configs?program=jkm')
        ->assertOk()
        ->assertJsonFragment(['program' => 'jkm'])
        ->assertJsonMissing(['program' => 'jkn']);

    getJson('/api/bpjs-rate-configs?program[]=jkm')->assertOk();

    $row = BpjsRateConfig::query()->create([
        'program' => 'jkm',
        'name' => 'JKM Uji',
        'employer_rate_percent' => '0.3000',
        'employee_rate_percent' => '0.0000',
        'wage_cap' => null,
        'employer_is_taxable_object' => true,
        'employee_is_tax_deductible' => false,
        'effective_from' => '2015-01-01',
        'effective_to' => '2015-12-31',
    ]);

    getJson("/api/bpjs-rate-configs/{$row->ulid}")->assertOk()->assertJsonPath('data.program', 'jkm');

    // Seed JKM berlaku tanpa batas sejak 2024; kosongkan agar PUT effective_to null tidak overlap.
    BpjsRateConfig::query()->where('program', 'jkm')->where('id', '!=', $row->id)->delete();

    putJson("/api/bpjs-rate-configs/{$row->ulid}", ['name' => 'JKM Uji Diubah', 'effective_to' => null])
        ->assertOk()
        ->assertJsonPath('data.name', 'JKM Uji Diubah');

    expect($row->fresh()->effective_to)->toBeNull();

    deleteJson("/api/bpjs-rate-configs/{$row->ulid}")->assertNoContent();
});

test('CRUD BPJS: tarif di luar rentang 0..99.9999 dan plafon desimal berlebih ditolak 422', function () {
    payrollUser();

    postJson('/api/bpjs-rate-configs', [
        'program' => 'jkk_low',
        'name' => 'X',
        'employer_rate_percent' => '150',
        'employee_rate_percent' => '0',
        'wage_cap' => '1.234',
        'employer_is_taxable_object' => true,
        'employee_is_tax_deductible' => false,
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['employer_rate_percent', 'wage_cap']);
});

test('CRUD BPJS: tarif tanpa flag pajak wajib diisi (422 tanpa 500)', function () {
    payrollUser();

    postJson('/api/bpjs-rate-configs', [
        'program' => 'jkk_high',
        'name' => 'Tanpa Flag',
        'employer_rate_percent' => '1',
        'employee_rate_percent' => '0',
        'effective_from' => '2031-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['employer_is_taxable_object', 'employee_is_tax_deductible']);
});

// ---------------------------------------------------------------------------
// Cabang kalkulator: BPJS & TER (error, nonaktif, Desember, overpayment, preview)
// ---------------------------------------------------------------------------

test('BPJS: setiap tingkat JKK memakai tarif karyawan nol dan perusahaan sesuai grup', function () {
    $calc = app(BpjsCalculator::class);

    foreach (['jkk_very_low', 'jkk_low', 'jkk_medium', 'jkk_high', 'jkk_very_high'] as $group) {
        $result = $calc->calculate('5000000', '2024-06-01', ['jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false], $group);

        expect($result['programs'])->toHaveCount(1)
            ->and($result['programs'][0]['program'])->toBe($group)
            ->and($result['total_employee'])->toBe('0');
    }
});

test('BPJS: peserta jkk nonaktif tidak memerlukan grup risiko', function () {
    $result = app(BpjsCalculator::class)->calculate('5000000', '2024-06-01', [
        'jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false,
    ], null);

    expect($result['programs'])->toBe([]);
});

test('BPJS: JKK dengan grup risiko di luar lima tingkat ditolak 422', function () {
    expect(fn () => app(BpjsCalculator::class)->calculate(
        '5000000', '2024-06-01', ['jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false], 'jkk_unknown',
    ))->toThrow(ApiErrorException::class);
});

test('BPJS: upah negatif ditolak 422 bpjs.invalid_amount', function () {
    expect(fn () => app(BpjsCalculator::class)->calculate('-1', '2024-06-01'))
        ->toThrow(ApiErrorException::class);
});

test('BPJS: upah berformat ilmiah ditolak 422 bpjs.invalid_amount', function () {
    expect(fn () => app(BpjsCalculator::class)->calculate('1e6', '2024-06-01'))
        ->toThrow(ApiErrorException::class);
});

test('BPJS: program jkn yang nonaktif pada tanggal tanpa konfigurasi tidak memicu error', function () {
    // Tanggal 2010 tidak punya konfigurasi, tetapi semua program dinonaktifkan sehingga tidak ada lookup.
    $result = app(BpjsCalculator::class)->calculate('5000000', '2010-01-01', [
        'jkn' => false, 'jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false,
    ]);

    expect($result['programs'])->toBe([]);
});

test('BPJS: JKN memakai plafon upah saat bruto di atas 12.000.000 (wage_base = plafon)', function () {
    $result = app(BpjsCalculator::class)->calculate('15000000', '2024-06-01', [
        'jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => false,
    ]);

    $jkn = collect($result['programs'])->firstWhere('program', 'jkn');

    // Bruto 15 juta melewati plafon 12 juta: basis dipotong ke plafon.
    expect($jkn['wage_base'])->toBe('12000000.00')
        ->and($jkn['employer_amount'])->toBe('480000');
});

test('TER: nilai bruto 0 pada lapisan pertama menghasilkan PPh 21 nol', function () {
    $result = app(Pph21TerCalculator::class)->calculateMonthlyTer('0', 'TK/0', '2024-06-01');

    expect($result['pph21'])->toBe('0')
        ->and($result['rate_percent'])->toBe('0.0000');
});

test('TER: PTKP tidak ditemukan pada tanggal berlaku ditolak 422 pph21.ptkp_config_missing', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'TK/0', '2010-01-01'))
        ->toThrow(ApiErrorException::class);
});

test('TER: kode PTKP yang tidak terdaftar ditolak 422 pph21.ptkp_config_missing', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('10000000', 'XX/9', '2024-06-01'))
        ->toThrow(ApiErrorException::class);
});

test('TER: bruto negatif ditolak 422 pph21.invalid_amount', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('-1', 'TK/0', '2024-06-01'))
        ->toThrow(ApiErrorException::class);
});

test('TER: bruto berformat ilmiah ditolak 422 pph21.invalid_amount', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateMonthlyTer('1e6', 'TK/0', '2024-06-01'))
        ->toThrow(ApiErrorException::class);
});

test('TER gross_up pada kategori B dan C konvergen dan memenuhi invariant', function (string $ptkp) {
    $calc = app(Pph21TerCalculator::class);
    $result = $calc->calculateMonthlyTer('10000000', $ptkp, '2024-06-01', 'gross_up');

    $check = $calc->calculateMonthlyTer(
        bcadd('10000000', $result['tax_allowance'], 0), $ptkp, '2024-06-01', 'gross',
    );

    expect($result['method'])->toBe('gross_up')
        ->and($check['pph21'])->toBe($result['tax_allowance']);
})->with(['K/1', 'K/3']);

test('Desember: pajak progresif memakai lapisan atas (PKP di atas 60 juta) dan batas tertinggi', function () {
    // Bruto setahun 500.000.000 -> PKP besar, melintasi lapisan 5/15/25/30%.
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '500000000', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    expect((int) $result['annual_tax'])->toBeGreaterThan(0)
        ->and($result['december_pph21'])->toBe($result['annual_tax']);
});

test('Desember: PKP di atas 5 miliar memakai lapisan 35%', function () {
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '6000000000', '0', '0', 12, 'TK/0', '2024-12-01',
    );

    // Pajak lapisan 35% harus menyumbang bagian dari total pajak tahunan.
    expect((int) $result['annual_tax'])->toBeGreaterThan(1000000000);
});

test('Desember: months_worked nol ditolak 422', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 0, 'TK/0', '2024-12-01',
    ))->toThrow(ApiErrorException::class);
});

test('Desember: lebih potong nol menghasilkan december_pph21 negatif tepat sebesar kelebihan', function () {
    // PKP 3.000.000 -> pajak 150.000 (5%). Sudah dipotong 200.000 -> restitusi 50.000.
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000999', '0', '200000', 12, 'TK/0', '2024-12-01',
    );

    expect($result['annual_tax'])->toBe('150000')
        ->and($result['december_pph21'])->toBe('-50000');
});

test('Desember: gross_up saat kurang potong menghasilkan tax_allowance dan december_pph21 sama', function () {
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 12, 'TK/0', '2024-12-01', 'gross_up',
    );

    expect($result['tax_allowance'])->toBe($result['december_pph21']);
});

test('Desember: gross_up saat lebih potong tidak menambah tunjangan (T = 0)', function () {
    $result = app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '500000', 12, 'TK/0', '2024-12-01', 'gross_up',
    );

    expect($result['tax_allowance'])->toBe('0')
        ->and((int) $result['december_pph21'])->toBeLessThan(0);
});

test('Desember: metode tidak dikenal ditolak 422', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 12, 'TK/0', '2024-12-01', 'bogus',
    ))->toThrow(ApiErrorException::class);
});

test('Desember: ytd_pph21_paid bernilai tidak valid ditolak 422', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '-5', 12, 'TK/0', '2024-12-01',
    ))->toThrow(ApiErrorException::class);
});

test('Desember: tanggal tanpa tabel progresif ditolak 422 pph21.progressive_bracket_missing', function () {
    expect(fn () => app(Pph21TerCalculator::class)->calculateDecemberAnnualization(
        '60000000', '0', '0', 12, 'TK/0', '2010-12-01',
    ))->toThrow(ApiErrorException::class);
});

test('preview-tax: mode monthly dengan blok BPJS mengembalikan iuran tanpa menulis DB', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly',
        'as_of_date' => '2024-06-01',
        'ptkp_code' => 'TK/0',
        'taxable_gross' => '10000000',
        'method' => 'gross_up',
        'bpjs_wage' => '10000000',
        'jkk_program' => 'jkk_low',
        'participation' => ['jkn' => true, 'jht' => true, 'jp' => true, 'jkm' => true, 'jkk' => true],
    ])->assertOk()
        ->assertJsonPath('mode', 'monthly')
        ->assertJsonPath('pph21.method', 'gross_up')
        ->assertJsonStructure(['bpjs' => ['programs', 'taxable_employer_benefit', 'deductible_employee_contribution']]);
});

test('preview-tax: mode december dengan blok BPJS dan metode gross_up', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'december',
        'as_of_date' => '2024-12-01',
        'ptkp_code' => 'TK/0',
        'ytd_taxable_gross' => '80000000',
        'ytd_employee_jht_jp' => '0',
        'ytd_pph21_paid' => '0',
        'months_worked' => 12,
        'method' => 'gross_up',
        'bpjs_wage' => '8000000',
        'jkk_program' => 'jkk_very_low',
        'participation' => ['jkn' => true, 'jht' => false, 'jp' => false, 'jkm' => false, 'jkk' => true],
    ])->assertOk()
        ->assertJsonPath('mode', 'december')
        ->assertJsonPath('pph21.method', 'gross_up')
        ->assertJsonStructure(['bpjs' => ['programs']]);
});

test('preview-tax: metode tidak dikenal dan bulan kerja di luar 1..12 ditolak 422', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly', 'as_of_date' => '2024-06-01', 'ptkp_code' => 'TK/0', 'taxable_gross' => '1', 'method' => 'bogus',
    ])->assertUnprocessable();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'december', 'as_of_date' => '2024-12-01', 'ptkp_code' => 'TK/0',
        'ytd_taxable_gross' => '1', 'ytd_employee_jht_jp' => '0', 'ytd_pph21_paid' => '0', 'months_worked' => 13,
    ])->assertUnprocessable();
});

test('preview-tax: mode december tanpa field wajib ditolak 422', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'december', 'as_of_date' => '2024-12-01', 'ptkp_code' => 'TK/0',
    ])->assertUnprocessable();
});

test('preview-tax: tanggal tanpa tabel TER ditolak 422 (fail-closed)', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly', 'as_of_date' => '2010-06-01', 'ptkp_code' => 'TK/0', 'taxable_gross' => '10000000',
    ])->assertUnprocessable();
});

test('preview-tax: BPJS tanpa konfigurasi tarif pada tanggal tersebut ditolak 422', function () {
    payrollUser();

    postJson('/api/payroll-rules/preview-tax', [
        'mode' => 'monthly',
        'as_of_date' => '2010-06-01',
        'ptkp_code' => 'TK/0',
        'taxable_gross' => '10000000',
        'bpjs_wage' => '5000000',
        'jkk_program' => 'jkk_low',
    ])->assertUnprocessable();
});
