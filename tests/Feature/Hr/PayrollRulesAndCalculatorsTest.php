<?php

use App\Exceptions\ApiErrorException;
use App\Models\BpjsRateConfig;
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

    expect(BpjsRateConfig::query()->count())->toBe(9)
        ->and(BpjsRateConfig::query()->where('program', 'jp')->value('wage_cap'))->toBe('10547400.00');
});
