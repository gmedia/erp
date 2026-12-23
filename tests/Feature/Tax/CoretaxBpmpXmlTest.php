<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Position;
use App\Models\User;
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
function bpmpSample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/bpmp/bpmp.xml'));
}

/**
 * Jalur setiap elemen sesuai urutan dokumen, dengan penanda `xsi:nil`. Sengaja tidak memakai pembanding
 * milik kode produksi.
 *
 * @return list<string>
 */
function bpmpOutline(string|DOMElement $xml, string $parent = ''): array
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
            array_push($outline, ...bpmpOutline($child, $path));
        }
    }

    return $outline;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bpmpBranch(array $overrides = []): Branch
{
    return Branch::factory()->create(['npwp_16' => '0999999999999999', 'nitku_22' => null, ...$overrides]);
}

/**
 * Karyawan dengan gaji pokok, profil HR, dan jabatan.
 *
 * @param  array<string, mixed>  $profile
 * @param  array<string, mixed>  $employment
 */
function bpmpEmployee(Branch $branch, string $name = 'Budi Santoso', string $salary = '10000000', array $profile = [], array $employment = []): Employee
{
    return payrollRunEmployee($branch, $salary, $profile, [
        'position_id' => Position::factory()->create(['name' => 'Staf Keuangan'])->id,
        'employment_status' => 'regular',
        ...$employment,
    ], $name)['employee'];
}

/**
 * Payroll run yang dihitung lewat endpoint produksi lalu disetujui, sehingga bruto dan PPh 21-nya nyata.
 */
function bpmpRun(Branch $branch, int $month = 3, string $type = PayrollRun::TYPE_REGULAR, string $status = PayrollRun::STATUS_APPROVED): PayrollRun
{
    Sanctum::actingAs(payrollRunActor(['hr_payroll', 'hr_payroll.calculate']), ['*']);
    $run = payrollRunDraft($branch, $month, ['run_type' => $type]);
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();
    $run->refresh()->update(['status' => $status]);

    return $run;
}

function bpmpRequester(): User
{
    return payrollRunActor(['coretax_export', 'coretax_export.create', 'hr_payroll', 'hr_payroll.export_coretax', 'hr_payroll.view_sensitive']);
}

/**
 * Menjalankan job ekspor seperti worker, termasuk failed() bila gagal.
 */
function bpmpExport(Branch $branch, int $month = 3, bool $simulation = false, string $type = CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML): CoretaxExportBatch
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
        'requested_by' => bpmpRequester()->id,
    ]);
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(app(CoretaxBatchDatasetResolver::class), app(CoretaxXmlExporter::class), app(CoretaxCsvExporter::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }

    return $batch->refresh();
}

function bpmpXml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * @return array<string, string> nama elemen => isi, untuk satu-satunya karyawan di berkas
 */
function bpmpValues(CoretaxExportBatch $batch): array
{
    $payrolls = simplexml_load_string(bpmpXml($batch))->ListOfMmPayroll->MmPayroll;
    expect($payrolls)->toHaveCount(1);

    return array_map(strval(...), iterator_to_array($payrolls->children()));
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function bpmpValidate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML, null);
}

/**
 * Ekspor gagal dengan pesan yang diharapkan dan tidak ada item yang tetap terklaim.
 *
 * @param  array<string, mixed>  $replace
 */
function bpmpExpectFailure(CoretaxExportBatch $batch, string $message, array $replace): void
{
    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($message, $replace))
        ->and($batch->error_message)->not->toContain('coretax_export.')
        ->and($batch->error_message)->not->toMatch('/\d{15,}|:[a-z]/')
        ->and($batch->storage_path)->toBeNull()
        ->and(PayrollItem::query()->whereNotNull('coretax_export_batch_id')->count())->toBe(0)
        ->and(PayrollItem::query()->where('coretax_export_status', '!=', PayrollItem::CORETAX_PENDING)->count())->toBe(0);
}

// ---------------------------------------------------------------------------
// Struktur: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML BPMP sama persis dengan contoh resmi DJP: nama, urutan, tingkatan, xsi:nil, dan akar', function (): void {
    $branch = bpmpBranch();
    // Contoh resmi memuat tiga karyawan.
    foreach (['Budi Santoso', 'Siti Aminah', 'Tono Wijaya'] as $name) {
        bpmpEmployee($branch, $name);
    }
    $run = bpmpRun($branch);

    $batch = bpmpExport($branch);
    $xml = bpmpXml($batch);
    $outline = bpmpOutline($xml);

    expect($outline)->toBe(bpmpOutline(bpmpSample()))
        ->and($outline)->toHaveCount(45)
        ->and($outline)->toContain('/MmPayrollBulk/ListOfMmPayroll/MmPayroll/CounterpartPassport (nil)')
        ->and($xml)->toContain('<MmPayrollBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and(bpmpSample())->toContain('<MmPayrollBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and($batch->record_count)->toBe(3)
        ->and($batch->total_tax_idr)->toBe($run->refresh()->total_tax_pph21)
        ->and(PayrollItem::query()->where('coretax_export_status', PayrollItem::CORETAX_EXPORTED)->count())->toBe(3);
});

test('acuan runtime BPMP identik byte demi byte dengan contoh resmi DJP', function (): void {
    expect(file_get_contents(resource_path('schemas/coretax/bpmp.xml')))->toBe(bpmpSample());
});

// ---------------------------------------------------------------------------
// Isi: identitas, bruto, tarif TER, dan nilai tetap
// ---------------------------------------------------------------------------

test('isi BPMP memakai NIK, jabatan, bruto kena pajak, dan tarif TER dari payroll', function (): void {
    $branch = bpmpBranch();
    bpmpEmployee($branch);
    $item = bpmpRun($branch)->items()->sole();
    // Gaji 10.000.000 + premi pemberi kerja JKK 0,54%, JKM 0,3%, dan JKN 4%.
    $gross = bcadd($item->gross_income, bcadd($item->bpjs_jkk_employer, bcadd($item->bpjs_jkm_employer, $item->bpjs_jkn_employer, 2), 2), 2);

    $batch = bpmpExport($branch);
    $values = bpmpValues($batch);

    expect((string) simplexml_load_string(bpmpXml($batch))->TIN)->toBe('0999999999999999')
        ->and(bccomp($values['Gross'], $gross, 2))->toBe(0)
        ->and($values)->toBe([
            'TaxPeriodMonth' => '3',
            'TaxPeriodYear' => '2026',
            'CounterpartOpt' => 'Resident',
            'CounterpartPassport' => '',
            'CounterpartTin' => '3174012345678901',
            'StatusTaxExemption' => 'TK/0',
            'Position' => 'Staf Keuangan',
            'TaxCertificate' => 'N/A',
            'TaxObjectCode' => '21-100-01',
            'Gross' => '10484000',
            'Rate' => '2.5',
            'IDPlaceOfBusinessActivity' => '0999999999999999000000',
            'WithholdingDate' => '2026-03-31',
        ])
        ->and($item->pph21_amount)->toBe('262100.00');
});

test('NITKU cabang, NPWP pengganti NIK, status K/I, dan gross-up ditulis sesuai format DJP', function (): void {
    $branch = bpmpBranch(['nitku_22' => '0999999999999999000002']);
    bpmpEmployee($branch, profile: [
        'ptkp_status' => 'K/I/2',
        'tax_calculation_method' => 'gross_up',
        ...array_fill_keys(['nik_encrypted', 'nik_last4', 'nik_hash'], null),
    ]);
    $item = bpmpRun($branch, month: 2)->items()->sole();
    $values = bpmpValues(bpmpExport($branch, month: 2));

    expect($values)->toMatchArray([
        'CounterpartTin' => '0123456789012345',
        'StatusTaxExemption' => 'K/2',
        'IDPlaceOfBusinessActivity' => '0999999999999999000002',
        'WithholdingDate' => '2026-02-28',
    ])
        ->and(bccomp($item->gross_up_allowance, '0', 2))->toBe(1)
        // PPh yang dihitung Coretax (Gross x Rate, dibulatkan ke bawah) sama dengan potongan payroll.
        ->and(bcdiv(bcmul($values['Gross'], $values['Rate'], 4), '100', 0) . '.00')->toBe($item->pph21_amount);
});

test('run reguler dan THR sebulan menjadi satu BPMP dengan tarif TER gabungan', function (): void {
    $branch = bpmpBranch();
    $employee = bpmpEmployee($branch);
    payrollRunSalary($employee, 'THR', '10000000');
    $runs = [bpmpRun($branch), bpmpRun($branch, type: PayrollRun::TYPE_THR)];

    $batch = bpmpExport($branch);
    $values = bpmpValues($batch);

    // TER kategori A 9% atas 20.484.000.
    expect($values)->toMatchArray(['Gross' => '20484000', 'Rate' => '9'])
        ->and($batch->total_tax_idr)->toBe('1843560.00')
        ->and($batch->total_tax_idr)->toBe(bcadd($runs[0]->refresh()->total_tax_pph21, $runs[1]->refresh()->total_tax_pph21, 2));
});

test('penghasilan di bawah batas TER tetap dilaporkan dengan tarif 0', function (): void {
    $branch = bpmpBranch();
    bpmpEmployee($branch, salary: '4000000');
    bpmpRun($branch);

    expect(bpmpValues(bpmpExport($branch))['Rate'])->toBe('0');
});

test('simulasi tanpa payroll menghasilkan daftar kosong yang sah', function (): void {
    $xml = bpmpXml(bpmpExport(bpmpBranch(), simulation: true));

    expect(bpmpOutline($xml))->toBe(['/MmPayrollBulk', '/MmPayrollBulk/TIN', '/MmPayrollBulk/ListOfMmPayroll']);
});

// ---------------------------------------------------------------------------
// Karyawan dan masa pajak yang bukan milik BPMP
// ---------------------------------------------------------------------------

test('pegawai tetap yang berhenti bulan itu tidak masuk BPMP dan itemnya tidak diklaim', function (): void {
    $branch = bpmpBranch();
    $staying = bpmpEmployee($branch, 'Budi Santoso');
    $leaving = bpmpEmployee($branch, 'Siti Aminah', employment: ['hire_date' => '2026-03-02', 'termination_date' => '2026-03-20']);
    // Berhenti bulan berikutnya: Maret belum menjadi masa pajak terakhirnya.
    $leavingLater = bpmpEmployee($branch, 'Tono Wijaya', employment: ['termination_date' => '2026-04-10']);
    bpmpRun($branch);

    $batch = bpmpExport($branch);
    $exported = fn (Employee $employee): string => PayrollItem::query()->where('employee_id', $employee->id)->sole()->coretax_export_status;

    expect(simplexml_load_string(bpmpXml($batch))->ListOfMmPayroll->MmPayroll)->toHaveCount(2)
        ->and($batch->record_count)->toBe(2)
        ->and($exported($staying))->toBe(PayrollItem::CORETAX_EXPORTED)
        ->and($exported($leavingLater))->toBe(PayrollItem::CORETAX_EXPORTED)
        ->and($exported($leaving))->toBe(PayrollItem::CORETAX_PENDING)
        ->and(PayrollItem::query()->where('employee_id', $leaving->id)->sole()->coretax_export_batch_id)->toBeNull();

    // Karyawan yang berhenti, dan hanya dia, ada di ekspor 1721-A1 masa yang sama.
    expect(bpmpExport($branch, type: CoretaxExportTemplate::TYPE_BUPOT21_A1_XML)->record_count)->toBe(1);
});

test('peserta magang menggagalkan ekspor BPMP, termasuk yang berhenti bulan itu', function (array $employment): void {
    $branch = bpmpBranch();
    bpmpEmployee($branch, 'Budi Santoso');
    $intern = bpmpEmployee($branch, 'Dewi Lestari', employment: ['employment_status' => 'intern', ...$employment]);
    bpmpRun($branch);

    bpmpExpectFailure(bpmpExport($branch), 'coretax_export.bpmp_not_permanent_employee', [
        'count' => 1,
        'names' => "Dewi Lestari ({$intern->employee_id})",
    ]);

    // Rekap CSV tetap memuat semua karyawan sebagai bahan pelaporan manual.
    expect(bpmpExport($branch, type: CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_CSV)->record_count)->toBe(2);
})->with(['masih magang' => [[]], 'selesai magang' => [['termination_date' => '2026-03-20']]]);

test('masa Desember ditolak karena dilaporkan lewat 1721-A1', function (): void {
    $branch = bpmpBranch();
    bpmpEmployee($branch);
    bpmpRun($branch, month: 12);

    bpmpExpectFailure(bpmpExport($branch, month: 12), 'coretax_export.bpmp_last_tax_period', ['branch' => $branch->name]);
});

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('data wajib yang kosong menggagalkan ekspor dengan pesan jelas dan melepas klaim item', function (
    string $message,
    array $branch = [],
    array $profile = [],
    array $employment = [],
): void {
    $branch = bpmpBranch($branch);
    bpmpEmployee($branch, 'Budi Santoso');
    $incomplete = bpmpEmployee($branch, 'Siti Aminah', profile: $profile, employment: $employment);
    bpmpRun($branch);

    bpmpExpectFailure(bpmpExport($branch), $message, [
        'branch' => $branch->name,
        'count' => 1,
        'names' => "Siti Aminah ({$incomplete->employee_id})",
    ]);
})->with([
    'NPWP cabang' => ['coretax_export.bpmp_branch_npwp_missing', ['npwp_16' => null]],
    'NIK dan NPWP karyawan' => fn (): array => ['coretax_export.bpmp_employee_identity_missing', [], ['nik_encrypted' => null, 'npwp_16_encrypted' => null]],
    'NPWP lama 15 digit tanpa NIK' => fn (): array => [
        'coretax_export.bpmp_employee_identity_missing',
        [],
        ['nik_encrypted' => null, ...EmployeeHrProfileFactory::piiColumns('npwp_16', '012345678901234')],
    ],
    'jabatan' => ['coretax_export.bpmp_position_missing', [], [], ['position_id' => null]],
]);

test('payroll run bulan yang sama yang belum disetujui menggagalkan ekspor dan menyebut run-nya', function (): void {
    $branch = bpmpBranch();
    $employee = bpmpEmployee($branch);
    payrollRunSalary($employee, 'THR', '10000000');
    bpmpRun($branch, type: PayrollRun::TYPE_THR, status: PayrollRun::STATUS_CALCULATED);
    $regular = bpmpRun($branch);

    // PPh run reguler dihitung di atas THR, sehingga tidak cocok dengan tarif TER atas bruto reguler saja.
    bpmpExpectFailure(bpmpExport($branch), 'coretax_export.bpmp_tax_mismatch', [
        'runs' => $regular->document_number,
        'count' => 1,
        'names' => "Budi Santoso ({$employee->employee_id})",
    ]);
});

test('pesan menyebut paling banyak lima karyawan dengan jumlah seluruhnya', function (): void {
    $branch = bpmpBranch();
    $employees = collect(range(1, 6))->map(fn (): Employee => bpmpEmployee($branch, employment: ['position_id' => null]));
    bpmpRun($branch);

    bpmpExpectFailure(bpmpExport($branch), 'coretax_export.bpmp_position_missing', [
        'count' => 6,
        'names' => $employees->take(5)->map(fn (Employee $employee): string => "Budi Santoso ({$employee->employee_id})")->implode(', '),
    ]);
});

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan menolak penyimpangan nama, urutan, tingkatan, dan format', function (string $pattern, string $replacement, string $message): void {
    $tampered = (string) preg_replace($pattern, $replacement, bpmpSample(), 1);
    $result = bpmpValidate($tampered);

    expect(bpmpValidate(bpmpSample()))->toBe(['valid' => true, 'applicable' => true, 'schema' => 'bpmp.xml', 'errors' => []])
        ->and($tampered)->not->toBe(bpmpSample())
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'nama elemen berubah' => ['#<StatusTaxExemption>(.*?)</StatusTaxExemption>#', '<TaxExemptOpt>$1</TaxExemptOpt>', "MmPayroll[1]: expected 'StatusTaxExemption' at position 6, found 'TaxExemptOpt'"],
    'urutan Gross dan Rate tertukar' => ['#(<Gross>.*?</Gross>)\s*(<Rate>.*?</Rate>)#', '$2$1', "expected 'Gross' at position 10, found 'Rate'"],
    'elemen WithholdingDate hilang' => ['#<WithholdingDate>.*?</WithholdingDate>#', '', "expected 'WithholdingDate' at position 13, found nothing"],
    'elemen tambahan' => ['#</WithholdingDate>#', '</WithholdingDate><Name/>', "expected no more elements at position 14, found 'Name'"],
    'MmPayroll tanpa ListOfMmPayroll' => ['#<ListOfMmPayroll>(.*)</ListOfMmPayroll>#s', '$1', "expected 'ListOfMmPayroll' at position 2, found 'MmPayroll'"],
    'akar BP21' => ['#MmPayrollBulk(.*)MmPayrollBulk#s', 'Bp21Bulk$1Bp21Bulk', "Root element must be 'MmPayrollBulk'"],
    'paspor kosong tanpa xsi:nil' => ['#<CounterpartPassport xsi:nil="true"/>#', '<CounterpartPassport/>', 'MmPayroll[1]/CounterpartPassport: xsi:nil does not match'],
    'xsi:nil pada elemen wajib' => ['#<Position>Sifu</Position>#', '<Position xsi:nil="true"/>', 'MmPayroll[1]/Position: xsi:nil does not match'],
    'jabatan kosong' => ['#<Position>Sifu</Position>#', '<Position/>', "MmPayroll[1]/Position: value '[REDACTED]'"],
    'NIK 15 digit' => ['#<CounterpartTin>3#', '<CounterpartTin>', "MmPayroll[1]/CounterpartTin: value '[REDACTED]'"],
    'status PTKP K/I' => ['#TK/0#', 'K/I/0', "MmPayroll[1]/StatusTaxExemption: value '[REDACTED]'"],
    'kewarganegaraan di luar daftar DJP' => ['#Resident#', 'WNI', "MmPayroll[1]/CounterpartOpt: value '[REDACTED]'"],
    'bruto berpemisah ribuan' => ['#<Gross>40000000<#', '<Gross>40.000.000<', "MmPayroll[1]/Gross: value '[REDACTED]'"],
    'tarif berkoma' => ['#<Rate>16<#', '<Rate>1,5<', "MmPayroll[1]/Rate: value '[REDACTED]'"],
    'tanggal bukan ISO' => ['#2024-10-21#', '21-10-2024', "MmPayroll[1]/WithholdingDate: value '[REDACTED]'"],
]);

test('muatan DOCTYPE dan ENTITY pada berkas BPMP ditolak sebelum parsing', function (): void {
    $payload = str_replace(
        ['<MmPayrollBulk ', 'Sifu'],
        ['<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><MmPayrollBulk ', '&xxe;'],
        bpmpSample(),
    );
    $result = bpmpValidate($payload);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toBe('XML contains a disallowed construct.');
});

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset U6 tanpa menghapus catatan, dan dapat di-rollback', function (): void {
    $migration = require database_path('migrations/2027_05_22_000100_backfill_coretax_bupot21_monthly_templates_to_djp_bpmp.php');
    $template = CoretaxExportTemplate::query()->where('code', 'CTX-BUPOT21-BLN-XML-2026')->firstOrFail();
    $official = $template->only(['schema_version', 'xml_namespace', 'mapping_config']);
    $approval = [
        'consultant_approved_at' => '2026-12-01 09:00:00',
        'consultant_approved_by_name' => 'Rina Wulandari',
        'consultant_license_ref' => 'KIP-004512',
        'u6_verification_notes' => 'Diperiksa terhadap SPT Masa November 2026.',
    ];

    expect($official['mapping_config']['root_element'])->toBe('MmPayrollBulk');

    // down() memulihkan bentuk lama sehingga up() diuji terhadap templat lama yang sebenarnya.
    $migration->down();
    $legacy = $template->refresh();

    expect($legacy->mapping_config['root_element'])->toBe('DaftarBuktiPotongPph21Bulanan')
        ->and($legacy->mapping_config['fields']['PenghasilanKenaPajak'])->toBe('taxable_gross')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:bupot-pph21-bulanan:2026')
        ->and($legacy->schema_version)->toBe('2026.1');

    $legacy->forceFill($approval)->save();
    $custom = CoretaxExportTemplate::factory()
        ->forType(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML)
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
            "Diperiksa terhadap SPT Masa November 2026.\n"
            . 'Persetujuan U6 sebelumnya oleh Rina Wulandari (KIP-004512) pada 2026-12-01 berlaku untuk struktur templat versi 2026.1.',
        )
        ->and($custom->refresh()->isConsultantApproved())->toBeTrue()
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);

    // Persetujuan struktur resmi juga tidak boleh terbawa ke struktur lama saat rollback.
    $template->forceFill([...$approval, 'u6_verification_notes' => $template->u6_verification_notes])->save();
    $migration->down();
    $template->refresh();

    expect($template->mapping_config['root_element'])->toBe('DaftarBuktiPotongPph21Bulanan')
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->u6_verification_notes)->toContain('versi 2026.1.')
        ->and($template->u6_verification_notes)->toContain('versi 2026.2.')
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
