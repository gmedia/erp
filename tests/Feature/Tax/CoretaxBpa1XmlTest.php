<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PayrollComponent;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Position;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use App\Support\ExportStorage;
use Database\Factories\EmployeeHrProfileFactory;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    payrollRunSeedReferenceData();
    $this->seed(CoretaxExportTemplateSeeder::class);
});

/**
 * Berkas contoh resmi DJP dari halaman Template XML pajak.go.id, disimpan tanpa perubahan.
 */
function bpa1Sample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/bpa1/bpa1.xml'));
}

/**
 * Jalur setiap elemen sesuai urutan dokumen, dengan penanda `xsi:nil`. Sengaja tidak memakai pembanding
 * milik kode produksi.
 *
 * @return list<string>
 */
function bpa1Outline(string|DOMElement $xml, string $parent = ''): array
{
    if (is_string($xml)) {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xml = $dom->documentElement;
    }

    $path = $parent . '/' . $xml->nodeName;
    $outline = [$path . ($xml->getAttribute('xsi:nil') === 'true' ? ' (nil)' : '')];

    foreach ($xml->childNodes as $child) {
        if ($child instanceof DOMElement) {
            array_push($outline, ...bpa1Outline($child, $path));
        }
    }

    return $outline;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bpa1Branch(array $overrides = []): Branch
{
    return Branch::factory()->create(['npwp_16' => '0999999999999999', 'nitku_22' => null, ...$overrides]);
}

/**
 * Karyawan yang mulai bekerja November 2026, sehingga setahun pajaknya cukup dua payroll run.
 *
 * @param  array<string, mixed>  $profile
 * @param  array<string, mixed>  $employment
 */
function bpa1Employee(Branch $branch, string $name = 'Budi Santoso', array $profile = [], array $employment = []): Employee
{
    return payrollRunEmployee($branch, '10000000', $profile, [
        'position_id' => Position::factory()->create(['name' => 'Staf Keuangan'])->id,
        'employment_status' => 'regular',
        'hire_date' => '2026-11-02',
        ...$employment,
    ], $name)['employee'];
}

/**
 * Payroll run yang dihitung lewat endpoint produksi lalu disetujui, sehingga bruto dan PPh 21-nya nyata.
 */
function bpa1Run(Branch $branch, int $month, string $type = PayrollRun::TYPE_REGULAR, string $status = PayrollRun::STATUS_APPROVED): PayrollRun
{
    Sanctum::actingAs(payrollRunActor(['hr_payroll', 'hr_payroll.calculate']), ['*']);
    $run = payrollRunDraft($branch, $month, ['run_type' => $type]);
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();
    $run->refresh()->update(['status' => $status]);

    return $run;
}

/**
 * Menjalankan job ekspor seperti worker, termasuk failed() bila gagal.
 */
function bpa1Export(Branch $branch, int $month = 12, bool $simulation = false, string $type = CoretaxExportTemplate::TYPE_BUPOT21_A1_XML): CoretaxExportBatch
{
    $template = CoretaxExportTemplate::query()->where('export_type', $type)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    $batch = CoretaxExportBatch::factory()->create([
        'branch_id' => $branch->id,
        'export_type' => $type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => $month,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
        'requested_by' => payrollRunActor(['coretax_export', 'coretax_export.create', 'hr_payroll', 'hr_payroll.export_coretax', 'hr_payroll.view_sensitive'])->id,
    ]);
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(app(CoretaxBatchDatasetResolver::class), app(CoretaxXmlExporter::class), app(CoretaxCsvExporter::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }

    return $batch->refresh();
}

function bpa1Xml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * @return list<array<string, string>> nama elemen => isi, per karyawan sesuai urutan di berkas
 */
function bpa1Slips(CoretaxExportBatch $batch): array
{
    $slips = [];

    foreach (simplexml_load_string(bpa1Xml($batch))->ListOfA1->A1 as $slip) {
        $slips[] = array_map(strval(...), iterator_to_array($slip->children()));
    }

    return $slips;
}

/**
 * Jumlah penghasilan bruto (angka 1 sampai 7 pada formulir BPA1).
 *
 * @param  array<string, string>  $slip
 */
function bpa1Gross(array $slip): string
{
    return array_reduce(
        ['SalaryPensionJhtTht', 'IncomeTaxBenefit', 'OtherBenefit', 'Honorarium', 'InsurancePaidByEmployer', 'Natura', 'TantiemBonusThr'],
        fn (string $total, string $element): string => bcadd($total, $slip[$element], 2),
        '0',
    );
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function bpa1Validate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_BUPOT21_A1_XML, null);
}

/**
 * Ekspor gagal dengan pesan yang diharapkan dan tidak ada item yang diklaim batch ini.
 *
 * @param  array<string, mixed>  $replace
 */
function bpa1ExpectFailure(CoretaxExportBatch $batch, string $message, array $replace): void
{
    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($message, ['year' => 2026, ...$replace]))
        ->and($batch->error_message)->not->toContain('coretax_export.')
        ->and($batch->error_message)->not->toMatch('/\d{15,}|:[a-z]/')
        ->and($batch->storage_path)->toBeNull()
        ->and(PayrollItem::query()->where('coretax_export_batch_id', $batch->id)->count())->toBe(0);
}

// ---------------------------------------------------------------------------
// Struktur dan isi: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML BPA1 setahun penuh sama persis dengan contoh resmi DJP dan mengelompokkan penghasilan dari payroll', function (): void {
    $branch = bpa1Branch();
    $facility = PayrollComponent::query()->create([
        'code' => 'HOUSING_FACILITY', 'name' => 'Fasilitas Tempat Tinggal', 'type' => 'benefit_in_kind',
        'is_taxable' => true, 'calculation_type' => 'fixed', 'sort_order' => 45, 'is_active' => true,
    ]);
    $gross = bpa1Employee($branch, 'Budi Santoso', employment: ['hire_date' => '2025-01-01']);
    payrollRunSalary($gross, 'TRANSPORT_ALLOWANCE', '1000000');
    payrollRunSalary($gross, 'MEAL_ALLOWANCE', '500000');
    payrollRunSalary($gross, $facility->code, '2000000');
    payrollRunSalary($gross, 'THR', '10000000');
    $grossUp = bpa1Employee($branch, 'Siti Aminah', ['tax_calculation_method' => 'gross_up'], ['hire_date' => '2025-06-16']);

    foreach (range(1, 12) as $month) {
        bpa1Run($branch, $month);

        if ($month === 3) {
            bpa1Run($branch, $month, PayrollRun::TYPE_THR);
        }
    }

    $batch = bpa1Export($branch);
    $xml = bpa1Xml($batch);
    $outline = bpa1Outline($xml);

    // Contoh resmi memuat dua karyawan.
    expect($outline)->toBe(bpa1Outline(bpa1Sample()))
        ->and($outline)->toHaveCount(59)
        ->and($outline)->toContain('/A1Bulk/ListOfA1/A1/CounterpartPassport (nil)')
        ->and($outline)->toContain('/A1Bulk/ListOfA1/A1/PrevWhTaxSlip (nil)')
        ->and($xml)->toContain('<A1Bulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and(bpa1Sample())->toContain('<A1Bulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and((string) simplexml_load_string($xml)->TIN)->toBe('0999999999999999')
        ->and($batch->record_count)->toBe(2);

    $paid = fn (Employee $employee, string $column): string => bcadd((string) PayrollItem::query()->where('employee_id', $employee->id)->sum($column), '0', 2);
    [$first, $second] = bpa1Slips($batch);

    // Uang makan (bukan objek pajak) tidak ditulis; premi = JKK 0,54% + JKM 0,3% + JKN 4% x 12 bulan.
    expect($first)->toBe([
        'WorkForSecondEmployer' => 'No',
        'TaxPeriodMonthStart' => '1',
        'TaxPeriodMonthEnd' => '12',
        'TaxPeriodYear' => '2026',
        'CounterpartOpt' => 'Resident',
        'CounterpartPassport' => '',
        'CounterpartTin' => '3174012345678901',
        'TaxExemptOpt' => 'TK/0',
        'StatusOfWithholding' => 'FullYear',
        'CounterpartPosition' => 'Staf Keuangan',
        'TaxObjectCode' => '21-100-01',
        'NumberOfMonths' => '0',
        'SalaryPensionJhtTht' => '120000000',
        'GrossUpOpt' => 'No',
        'IncomeTaxBenefit' => '0',
        'OtherBenefit' => '12000000',
        'Honorarium' => '0',
        'InsurancePaidByEmployer' => '5808000',
        'Natura' => '24000000',
        'TantiemBonusThr' => '10000000',
        'PensionContributionJhtThtFee' => '3600000',
        'Zakat' => '0',
        'PrevWhTaxSlip' => '',
        'TaxCertificate' => 'N/A',
        'Article21IncomeTax' => '0',
        'IDPlaceOfBusinessActivity' => '0999999999999999000000',
        'WithholdingDate' => '2026-12-31',
    ])
        // Bruto 171.808.000 - biaya jabatan 6.000.000 - iuran 3.600.000 - PTKP 54.000.000 = PKP 108.208.000.
        // PPh = 5% x 60.000.000 + 15% x 48.208.000.
        ->and(bpa1Gross($first))->toBe('171808000.00')
        ->and($paid($gross, 'pph21_amount'))->toBe('10231200.00');

    // Gross-up: tunjangan PPh sama dengan PPh setahun, sehingga Coretax boleh menghitungnya sendiri.
    expect($second)->toMatchArray([
        'TaxPeriodMonthStart' => '1',
        'StatusOfWithholding' => 'FullYear',
        'SalaryPensionJhtTht' => '120000000',
        'GrossUpOpt' => 'Yes',
        'OtherBenefit' => '0',
    ])
        ->and($second['IncomeTaxBenefit'] . '.00')->toBe($paid($grossUp, 'pph21_amount'))
        ->and((int) $second['IncomeTaxBenefit'])->toBeGreaterThan(0)
        ->and(bcadd(bpa1Gross($first), bpa1Gross($second), 2))->toBe($batch->total_dpp_idr)
        ->and(bcadd($paid($gross, 'pph21_amount'), $paid($grossUp, 'pph21_amount'), 2))->toBe($batch->total_tax_idr);
});

test('acuan runtime BPA1 identik byte demi byte dengan contoh resmi DJP', function (): void {
    expect(file_get_contents(resource_path('schemas/coretax/bpa1.xml')))->toBe(bpa1Sample());
});

test('ekspor gagal bila nama, urutan, atau xsi:nil elemen di templat menyimpang dari contoh resmi', function (Closure $tamper, string $message): void {
    $branch = bpa1Branch();
    bpa1Employee($branch);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);

    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_BUPOT21_A1_XML)->firstOrFail();
    $mapping = $template->mapping_config;
    $fields = &$mapping['document']['ListOfA1']['fields']['A1']['fields'];
    $fields = $tamper($fields);
    $template->forceFill(['mapping_config' => $mapping])->save();

    $batch = bpa1Export($branch);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toContain($message)
        ->and($batch->storage_path)->toBeNull();
})->with([
    'nama BPMP dipakai di BPA1' => [
        fn (array $fields): array => array_combine(str_replace('TaxExemptOpt', 'StatusTaxExemption', array_keys($fields)), $fields),
        "expected 'TaxExemptOpt' at position 8, found 'StatusTaxExemption'",
    ],
    'urutan terbalik' => [
        fn (array $fields): array => array_reverse($fields, true),
        "expected 'WorkForSecondEmployer' at position 1, found 'WithholdingDate'",
    ],
    'PrevWhTaxSlip tanpa xsi:nil' => [
        fn (array $fields): array => [...$fields, 'PrevWhTaxSlip' => ['value' => '']],
        'A1[1]/PrevWhTaxSlip: xsi:nil does not match',
    ],
]);

test('lembur dan potongan cuti tanpa gaji masuk kelompok yang benar dan jumlahnya sama dengan bruto payroll', function (): void {
    $branch = bpa1Branch(['nitku_22' => '0999999999999999000002']);
    $employee = bpa1Employee($branch, profile: array_fill_keys(['nik_encrypted', 'nik_last4', 'nik_hash'], null));
    OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-11-10',
        'status' => OvertimeRequest::STATUS_APPROVED, 'multiplier_hours' => '5.50', 'hourly_divisor_snapshot' => 173,
        'duration_minutes' => 180,
    ]);
    AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-11-12',
        'status' => AttendanceRecord::STATUS_ABSENT,
    ]);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);

    $batch = bpa1Export($branch);
    [$slip] = bpa1Slips($batch);

    // Lembur 5,5 x 10.000.000 / 173; potongan satu hari = 10.000.000 / 22.
    expect($slip)->toMatchArray([
        'CounterpartTin' => '0123456789012345',
        'SalaryPensionJhtTht' => '19545454.55',
        'OtherBenefit' => '317919.07',
        'IDPlaceOfBusinessActivity' => '0999999999999999000002',
    ])->and(bpa1Gross($slip))->toBe($batch->total_dpp_idr);
});

test('gross-up yang lebih bayar di masa pajak terakhir ditulis dengan tunjangan yang sudah dibayar', function (): void {
    $branch = bpa1Branch();
    $employee = bpa1Employee($branch, profile: ['tax_calculation_method' => 'gross_up']);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);
    $allowance = (string) PayrollItem::query()->where('employee_id', $employee->id)->sum('gross_up_allowance');

    [$slip] = bpa1Slips(bpa1Export($branch));

    // Dua bulan kerja masih di bawah PTKP: PPh setahun 0, tetapi tunjangan November sudah menjadi penghasilan.
    expect(bccomp($allowance, '0', 2))->toBe(1)
        ->and($slip['GrossUpOpt'])->toBe('No')
        ->and(bccomp($slip['IncomeTaxBenefit'], $allowance, 2))->toBe(0);
});

test('simulasi tanpa payroll menghasilkan daftar kosong yang sah', function (): void {
    $xml = bpa1Xml(bpa1Export(bpa1Branch(), simulation: true));

    expect(bpa1Outline($xml))->toBe(['/A1Bulk', '/A1Bulk/TIN', '/A1Bulk/ListOfA1']);
});

// ---------------------------------------------------------------------------
// Masa pajak terakhir, bulan bekerja, dan cabang
// ---------------------------------------------------------------------------

test('1721-A1 hanya memuat karyawan pada masa pajak terakhirnya', function (): void {
    $branch = bpa1Branch();
    bpa1Employee($branch, 'Budi Santoso');
    bpa1Employee($branch, 'Siti Aminah', employment: [
        'termination_date' => '2026-11-20',
        'position_id' => Position::factory()->create(['name' => 'Staf Gudang'])->id,
    ]);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);

    $november = bpa1Slips(bpa1Export($branch, month: 11));
    $december = bpa1Slips(bpa1Export($branch, month: 12));

    expect($november)->toHaveCount(1)
        ->and($november[0])->toMatchArray([
            'CounterpartPosition' => 'Staf Gudang',
            'TaxPeriodMonthStart' => '11',
            'TaxPeriodMonthEnd' => '11',
            'StatusOfWithholding' => 'PartialYear',
            'NumberOfMonths' => '0',
            'WithholdingDate' => '2026-11-30',
        ])
        ->and($december)->toHaveCount(1)
        ->and($december[0])->toMatchArray([
            'CounterpartPosition' => 'Staf Keuangan',
            'TaxPeriodMonthStart' => '11',
            'TaxPeriodMonthEnd' => '12',
            'StatusOfWithholding' => 'PartialYear',
            'SalaryPensionJhtTht' => '20000000',
        ]);
});

test('bulan tanpa karyawan yang berhenti tidak memiliki data 1721-A1', function (): void {
    $branch = bpa1Branch();
    bpa1Employee($branch);
    bpa1Run($branch, 11);

    bpa1ExpectFailure(bpa1Export($branch, month: 11), 'coretax_export.no_eligible_records', []);
});

test('karyawan yang masuk setelah payroll bulan itu dihitung tetap ditulis sejak bulan masuknya', function (): void {
    $branch = bpa1Branch();
    bpa1Employee($branch, employment: ['hire_date' => '2026-10-28']);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);

    [$slip] = bpa1Slips(bpa1Export($branch));

    expect($slip)->toMatchArray(['TaxPeriodMonthStart' => '10', 'TaxPeriodMonthEnd' => '12', 'SalaryPensionJhtTht' => '20000000']);
});

test('karyawan yang pindah cabang ber-NPWP sama mendapat satu 1721-A1 di cabang terakhirnya', function (): void {
    $origin = bpa1Branch();
    $destination = bpa1Branch(['nitku_22' => '0999999999999999000002']);
    $employee = bpa1Employee($origin);
    bpa1Run($origin, 11);
    $employee->employments()->update(['branch_id' => $destination->id]);
    bpa1Run($destination, 12);

    [$slip] = bpa1Slips(bpa1Export($destination));

    expect($slip)->toMatchArray([
        'TaxPeriodMonthStart' => '11',
        'SalaryPensionJhtTht' => '20000000',
        'IDPlaceOfBusinessActivity' => '0999999999999999000002',
    ]);
    bpa1ExpectFailure(bpa1Export($origin), 'coretax_export.no_eligible_records', []);
});

test('karyawan yang pindah ke cabang ber-NPWP lain menggagalkan ekspor karena payroll-nya tidak lengkap', function (): void {
    $origin = bpa1Branch(['npwp_16' => '0888888888888888']);
    $destination = bpa1Branch();
    $employee = bpa1Employee($origin, employment: ['hire_date' => '2026-10-01']);
    bpa1Run($origin, 10);
    bpa1Run($origin, 11);
    $employee->employments()->update(['branch_id' => $destination->id]);
    bpa1Run($destination, 12);

    bpa1ExpectFailure(bpa1Export($destination), 'coretax_export.bpa1_payroll_months_missing', [
        'branch' => $destination->name,
        'months' => '11',
        'count' => 1,
        'names' => "Budi Santoso ({$employee->employee_id})",
    ]);
});

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('data wajib yang kosong menggagalkan ekspor dengan pesan yang menyebut cabang, tahun, dan karyawan', function (
    string $message,
    array $branch = [],
    array $profile = [],
    array $employment = [],
): void {
    $branch = bpa1Branch($branch);
    bpa1Employee($branch, 'Budi Santoso');
    $incomplete = bpa1Employee($branch, 'Siti Aminah', $profile, $employment);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);

    bpa1ExpectFailure(bpa1Export($branch), $message, [
        'branch' => $branch->name,
        'count' => 1,
        'names' => "Siti Aminah ({$incomplete->employee_id})",
    ]);
})->with([
    'NPWP cabang' => ['coretax_export.bpa1_branch_npwp_missing', ['npwp_16' => null]],
    'peserta magang' => ['coretax_export.bpa1_not_permanent_employee', [], [], ['employment_status' => 'intern']],
    'NIK dan NPWP karyawan' => ['coretax_export.bpa1_employee_identity_missing', [], ['nik_encrypted' => null, 'npwp_16_encrypted' => null]],
    'NPWP lama 15 digit tanpa NIK' => fn (): array => [
        'coretax_export.bpa1_employee_identity_missing',
        [],
        ['nik_encrypted' => null, ...EmployeeHrProfileFactory::piiColumns('npwp_16', '012345678901234')],
    ],
    'jabatan' => ['coretax_export.bpa1_position_missing', [], [], ['position_id' => null]],
    'status PTKP K/I' => ['coretax_export.bpa1_ptkp_not_reportable', [], ['ptkp_status' => 'K/I/1']],
]);

test('bulan tanpa payroll yang disetujui menggagalkan ekspor dan disebutkan', function (): void {
    $branch = bpa1Branch();
    $employee = bpa1Employee($branch, employment: ['hire_date' => '2026-09-01']);
    bpa1Run($branch, 9);
    bpa1Run($branch, 11, status: PayrollRun::STATUS_CALCULATED);
    bpa1Run($branch, 12);

    bpa1ExpectFailure(bpa1Export($branch), 'coretax_export.bpa1_payroll_months_missing', [
        'branch' => $branch->name,
        'months' => '10, 11',
        'count' => 1,
        'names' => "Budi Santoso ({$employee->employee_id})",
    ]);
});

test('karyawan yang dipekerjakan kembali dengan mengubah tanggal masuk tidak menyembunyikan jeda kerjanya', function (): void {
    $branch = bpa1Branch();
    $employee = bpa1Employee($branch, employment: ['hire_date' => '2026-09-01']);
    bpa1Run($branch, 9);
    $employee->employments()->update(['hire_date' => '2026-12-01']);
    bpa1Run($branch, 12);

    bpa1ExpectFailure(bpa1Export($branch), 'coretax_export.bpa1_payroll_months_missing', [
        'branch' => $branch->name,
        'months' => '10, 11',
        'count' => 1,
        'names' => "Budi Santoso ({$employee->employee_id})",
    ]);
});

test('potongan setahun yang berbeda dari tarif Pasal 17 menggagalkan ekspor', function (): void {
    $branch = bpa1Branch();
    $employee = bpa1Employee($branch);
    bpa1Run($branch, 11);
    // Tanggal berhenti baru diisi setelah payroll November dihitung dengan TER.
    $employee->employments()->update(['termination_date' => '2026-11-20']);

    bpa1ExpectFailure(bpa1Export($branch, month: 11), 'coretax_export.bpa1_tax_mismatch', [
        'branch' => $branch->name,
        'count' => 1,
        'names' => "Budi Santoso ({$employee->employee_id})",
    ]);
});

test('ekspor 1721-A1 yang berhasil maupun gagal tidak mengubah klaim ekspor bulanan', function (): void {
    $branch = bpa1Branch();
    $employee = bpa1Employee($branch);
    bpa1Run($branch, 11);
    bpa1Run($branch, 12);
    $monthly = bpa1Export($branch, 11, type: CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $claims = fn (): array => PayrollItem::query()->orderBy('id')->get(['coretax_export_batch_id', 'coretax_export_status'])->toArray();
    $expected = [
        ['coretax_export_batch_id' => $monthly->id, 'coretax_export_status' => PayrollItem::CORETAX_EXPORTED],
        ['coretax_export_batch_id' => null, 'coretax_export_status' => PayrollItem::CORETAX_PENDING],
    ];

    expect($monthly->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and(bpa1Export($branch)->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($claims())->toBe($expected);

    $employee->employments()->update(['position_id' => null]);

    expect(bpa1Export($branch)->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($claims())->toBe($expected);
});

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan menolak penyimpangan nama, urutan, tingkatan, dan format', function (string $pattern, string $replacement, string $message): void {
    $tampered = (string) preg_replace($pattern, $replacement, bpa1Sample(), 1);
    $result = bpa1Validate($tampered);

    expect(bpa1Validate(bpa1Sample()))->toBe(['valid' => true, 'applicable' => true, 'schema' => 'bpa1.xml', 'errors' => []])
        ->and($tampered)->not->toBe(bpa1Sample())
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'nama elemen berubah' => ['#<TaxExemptOpt>(.*?)</TaxExemptOpt>#', '<StatusTaxExemption>$1</StatusTaxExemption>', "A1[1]: expected 'TaxExemptOpt' at position 8, found 'StatusTaxExemption'"],
    'urutan Honorarium dan OtherBenefit tertukar' => ['#(<OtherBenefit>.*?</OtherBenefit>)\s*(<Honorarium>.*?</Honorarium>)#', '$2$1', "expected 'OtherBenefit' at position 16, found 'Honorarium'"],
    'elemen WithholdingDate hilang' => ['#<WithholdingDate>.*?</WithholdingDate>#', '', "expected 'WithholdingDate' at position 27, found nothing"],
    'elemen tambahan' => ['#</WithholdingDate>#', '</WithholdingDate><Name/>', "expected no more elements at position 28, found 'Name'"],
    'A1 tanpa ListOfA1' => ['#<ListOfA1>(.*)</ListOfA1>#s', '$1', "expected 'ListOfA1' at position 2, found 'A1'"],
    'akar BPA2' => ['#A1Bulk(.*)A1Bulk#s', 'A2Bulk$1A2Bulk', "Root element must be 'A1Bulk'"],
    'bukti potong sebelumnya kosong tanpa xsi:nil' => ['#<PrevWhTaxSlip xsi:nil="true"/>#', '<PrevWhTaxSlip/>', 'A1[1]/PrevWhTaxSlip: xsi:nil does not match'],
    'xsi:nil pada elemen wajib' => ['#<Zakat>10000000</Zakat>#', '<Zakat xsi:nil="true"/>', 'A1[1]/Zakat: xsi:nil does not match'],
    'jabatan kosong' => ['#<CounterpartPosition>TESTER</CounterpartPosition>#', '<CounterpartPosition/>', "A1[1]/CounterpartPosition: value '[REDACTED]'"],
    'status PTKP K/I' => ['#K/3#', 'K/I/3', "A1[1]/TaxExemptOpt: value '[REDACTED]'"],
    'status pemotongan di luar daftar DJP' => ['#PartialYear#', 'SetahunPenuh', "A1[1]/StatusOfWithholding: value '[REDACTED]'"],
    'bulan 13' => ['#<TaxPeriodMonthEnd>4<#', '<TaxPeriodMonthEnd>13<', "A1[1]/TaxPeriodMonthEnd: value '[REDACTED]'"],
    'gross-up bukan Yes atau No' => ['#<GrossUpOpt>Yes<#', '<GrossUpOpt>true<', "A1[1]/GrossUpOpt: value '[REDACTED]'"],
    'gaji berpemisah ribuan' => ['#<SalaryPensionJhtTht>150000000<#', '<SalaryPensionJhtTht>150.000.000<', "A1[1]/SalaryPensionJhtTht: value '[REDACTED]'"],
    'nominal negatif' => ['#<IncomeTaxBenefit>0<#', '<IncomeTaxBenefit>-1<', "A1[1]/IncomeTaxBenefit: value '[REDACTED]'"],
    'NIK 15 digit' => ['#<CounterpartTin>3#', '<CounterpartTin>', "A1[1]/CounterpartTin: value '[REDACTED]'"],
    'tanggal bukan ISO' => ['#2024-04-30#', '30-04-2024', "A1[1]/WithholdingDate: value '[REDACTED]'"],
]);

test('muatan DOCTYPE dan ENTITY pada berkas BPA1 ditolak sebelum parsing', function (): void {
    $payload = str_replace(
        ['<A1Bulk ', 'TESTER'],
        ['<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><A1Bulk ', '&xxe;'],
        bpa1Sample(),
    );
    $result = bpa1Validate($payload);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toBe('XML contains a disallowed construct.');
});

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset U6 tanpa menghapus catatan, dan dapat di-rollback', function (): void {
    $migration = require database_path('migrations/2027_05_23_000100_backfill_coretax_bupot21_a1_templates_to_djp_bpa1.php');
    $template = CoretaxExportTemplate::query()->where('code', 'CTX-BUPOT21-A1-XML-2026')->firstOrFail();
    $official = $template->only(['schema_version', 'xml_namespace', 'mapping_config']);
    $approval = [
        'consultant_approved_at' => '2026-12-01 09:00:00',
        'consultant_approved_by_name' => 'Rina Wulandari',
        'consultant_license_ref' => 'KIP-004512',
        'u6_verification_notes' => 'Diperiksa terhadap 1721-A1 tahun pajak 2025.',
    ];

    expect($official['mapping_config']['root_element'])->toBe('A1Bulk');

    // down() memulihkan bentuk lama sehingga up() diuji terhadap templat lama yang sebenarnya.
    $migration->down();
    $legacy = $template->refresh();

    expect($legacy->mapping_config['root_element'])->toBe('DaftarBuktiPotong1721A1')
        ->and($legacy->mapping_config['fields']['PenghasilanKenaPajak'])->toBe('taxable_gross')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:bupot-1721-a1:2026')
        ->and($legacy->schema_version)->toBe('2026.1');

    $legacy->forceFill($approval)->save();
    $custom = CoretaxExportTemplate::factory()
        ->forType(CoretaxExportTemplate::TYPE_BUPOT21_A1_XML)
        ->consultantApproved()
        ->create();
    $untouched = CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray();

    $migration->up();
    $migration->up();
    $template->refresh();

    expect($template->only(['schema_version', 'xml_namespace', 'mapping_config']))->toBe($official)
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->consultant_approved_by_name)->toBeNull()
        ->and($template->consultant_license_ref)->toBeNull()
        ->and($template->u6_verification_notes)->toBe(
            "Diperiksa terhadap 1721-A1 tahun pajak 2025.\n"
            . 'Persetujuan U6 sebelumnya oleh Rina Wulandari (KIP-004512) pada 2026-12-01 berlaku untuk struktur templat versi 2026.1.',
        )
        ->and($custom->refresh()->isConsultantApproved())->toBeTrue()
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);

    // Persetujuan struktur resmi juga tidak boleh terbawa ke struktur lama saat rollback.
    $template->forceFill([...$approval, 'u6_verification_notes' => $template->u6_verification_notes])->save();
    $migration->down();
    $template->refresh();

    expect($template->mapping_config['root_element'])->toBe('DaftarBuktiPotong1721A1')
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->u6_verification_notes)->toContain('versi 2026.1.')
        ->and($template->u6_verification_notes)->toContain('versi 2026.2.')
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
