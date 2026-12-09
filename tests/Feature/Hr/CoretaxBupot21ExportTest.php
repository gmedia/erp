<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\User;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxBupot21Dataset;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Database\Factories\EmployeeHrProfileFactory;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('hr');

const BUPOT_NIK = '3174012345678901';
const BUPOT_NPWP = '0123456789012345';

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    // Job dijalankan manual (bupotRunJob) agar status antre/gagal dapat diperiksa.
    Queue::fake();
});

/**
 * @param  list<string>  $permissions
 */
function bupotUser(?Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $employee->permissions()->sync(array_map(
        fn (string $name): int => Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id,
        $permissions,
    ));

    return $user;
}

/** @return list<string> */
function bupotFullPermissions(): array
{
    return ['coretax_export', 'coretax_export.create', 'hr_payroll', 'hr_payroll.export_coretax', 'hr_payroll.view_sensitive'];
}

function bupotTemplate(string $type, bool $approved = true): CoretaxExportTemplate
{
    (new CoretaxExportTemplateSeeder)->run();

    $template = CoretaxExportTemplate::query()->where('export_type', $type)->firstOrFail();
    $template->forceFill([
        'consultant_approved_at' => $approved ? now() : null,
        'consultant_approved_by_name' => $approved ? 'Konsultan Pajak' : null,
        'consultant_license_ref' => $approved ? 'KONS-000001' : null,
    ])->save();

    return $template->refresh();
}

function bupotEmployee(string $name = 'Budi Santoso'): Employee
{
    $employee = Employee::factory()->create(['name' => $name]);

    EmployeeHrProfile::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => null,
        'ptkp_status' => 'K/1',
        ...EmployeeHrProfileFactory::piiColumns('nik', BUPOT_NIK),
        ...EmployeeHrProfileFactory::piiColumns('npwp_16', BUPOT_NPWP),
    ]);

    return $employee->refresh();
}

function bupotRun(Branch $branch, int $month, string $status = PayrollRun::STATUS_APPROVED, string $type = PayrollRun::TYPE_REGULAR): PayrollRun
{
    return PayrollRun::factory()->create([
        'branch_id' => $branch->id,
        'period_year' => 2026,
        'period_month' => $month,
        'run_type' => $type,
        'status' => $status,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bupotItem(PayrollRun $run, Employee $employee, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_run_id' => $run->id,
        'employee_id' => $employee->id,
        'branch_id' => $run->branch_id,
        'ptkp_status' => 'K/1',
        'ter_category' => 'B',
        'tax_calculation_method' => 'gross',
        'gross_income' => '10000000.00',
        'non_taxable_allowances' => '500000.00',
        'bpjs_jkk_employer' => '24000.00',
        'bpjs_jkm_employer' => '30000.00',
        'bpjs_jkn_employer' => '400000.00',
        'bpjs_jht_employee' => '200000.00',
        'bpjs_jp_employee' => '100000.00',
        'pph21_amount' => '250000.00',
    ], $overrides));
}

/**
 * @return array<string, mixed>
 */
function bupotPayload(Branch $branch, CoretaxExportTemplate $template, int $month = 3, bool $simulation = false): array
{
    return [
        'branch_id' => $branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => $month,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
    ];
}

function bupotRunJob(CoretaxExportBatch $batch): void
{
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(app(CoretaxBatchDatasetResolver::class), app(CoretaxXmlExporter::class), app(CoretaxCsvExporter::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }
}

/**
 * Antre batch lewat endpoint (202), jalankan job, kembalikan batch segar.
 */
function bupotExport(User $user, Branch $branch, CoretaxExportTemplate $template, int $month = 3, bool $simulation = false): CoretaxExportBatch
{
    Sanctum::actingAs($user, ['*']);

    $ulid = postJson('/api/coretax-exports', bupotPayload($branch, $template, $month, $simulation))
        ->assertStatus(202)
        ->json('data.ulid');

    $batch = CoretaxExportBatch::query()->where('ulid', $ulid)->firstOrFail();
    bupotRunJob($batch);

    return $batch->refresh();
}

function bupotFile(CoretaxExportBatch $batch): string
{
    return Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * Baris CSV hasil ekspor (BOM dibuang) sebagai array kolom, memakai parser CSV sebenarnya.
 *
 * @return list<list<string|null>>
 */
function bupotCsvRows(string $csv): array
{
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
    rewind($stream);

    $rows = [];
    while (($row = fgetcsv($stream, null, ',', '"', '\\')) !== false) {
        $rows[] = $row;
    }
    fclose($stream);

    return $rows;
}

// ---------------------------------------------------------------------------
// Template
// ---------------------------------------------------------------------------

test('migrasi dan seeder membuat tiga template bupot 21 secara idempoten tanpa menimpa U6', function (): void {
    $migration = require base_path('database/migrations/2026_12_25_000013_seed_coretax_bupot21_templates.php');
    $migration->up();
    $migration->up();
    $this->seed(CoretaxExportTemplateSeeder::class);
    $this->seed(CoretaxExportTemplateSeeder::class);

    foreach (CoretaxExportTemplate::BUPOT21_TYPES as $type) {
        expect(CoretaxExportTemplate::query()->where('export_type', $type)->count())->toBe(1);
    }

    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML)->firstOrFail();
    expect($template->isConsultantApproved())->toBeFalse();

    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KONS-000777'])->save();
    $this->seed(CoretaxExportTemplateSeeder::class);
    $migration->up();

    expect($template->refresh()->consultant_license_ref)->toBe('KONS-000777');

    $migration->down();
    expect(CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_BUPOT21_A1_XML)->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------
// Bulanan XML
// ---------------------------------------------------------------------------

test('bulanan XML: nilai di-escape, NIK/NPWP terdekripsi, item ditandai exported, unduhan sukses', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $employee = bupotEmployee('Budi & <Santoso> "Jr"');
    $item = bupotItem(bupotRun($branch, 3), $employee);
    $user = bupotUser($branch, bupotFullPermissions());

    $batch = bupotExport($user, $branch, $template);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($batch->record_count)->toBe(1)
        ->and($batch->consultant_signoff_ref)->toBe('KONS-000001');

    $xml = bupotFile($batch);
    $dom = new DOMDocument;
    expect($dom->loadXML($xml))->toBeTrue();
    $ns = 'urn:djp:coretax:bupot-pph21-bulanan:2026';
    $value = fn (string $tag): string => $dom->getElementsByTagNameNS($ns, $tag)->item(0)->textContent;

    expect($value('NamaPenerima'))->toBe('Budi & <Santoso> "Jr"')
        ->and($xml)->toContain('Budi &amp; &lt;Santoso&gt;')
        ->and($value('Nik'))->toBe(BUPOT_NIK)
        ->and($value('Npwp'))->toBe(BUPOT_NPWP)
        ->and($value('PenghasilanBruto'))->toBe('10000000.00')
        ->and($value('PenghasilanKenaPajak'))->toBe('9954000.00')
        ->and($value('Pph21Dipotong'))->toBe('250000.00')
        ->and($value('Pph21LebihBayar'))->toBe('0.00')
        ->and($value('StatusPph21'))->toBe('dipotong')
        ->and($batch->total_tax_idr)->toBe('250000.00')
        ->and($batch->total_dpp_idr)->toBe('9954000.00');

    $item->refresh();
    expect($item->coretax_export_batch_id)->toBe($batch->id)
        ->and($item->coretax_export_status)->toBe('exported');

    $download = getJson("/api/coretax-exports/{$batch->ulid}/download")->assertOk();
    expect($download->headers->get('Content-Type'))->toContain('application/xml')
        ->and($download->streamedContent())->toBe($xml);
});

test('bulanan XML: hanya run approved/posted/paid, hanya cabang dan masa terkait, tanpa item terklaim', function (): void {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $employee = bupotEmployee();

    $approvedRun = bupotRun($branch, 3, PayrollRun::STATUS_APPROVED, PayrollRun::TYPE_REGULAR);
    $claimedElsewhere = CoretaxExportBatch::factory()->create(['branch_id' => $branch->id]);

    $good = [
        bupotItem($approvedRun, bupotEmployee('Siti Aminah')),
        bupotItem(bupotRun($branch, 3, PayrollRun::STATUS_PAID, PayrollRun::TYPE_BONUS), $employee),
        bupotItem(bupotRun($branch, 3, PayrollRun::STATUS_POSTED, PayrollRun::TYPE_OFF_CYCLE), $employee),
    ];
    $skipped = [
        bupotItem(bupotRun($branch, 3, PayrollRun::STATUS_DRAFT, PayrollRun::TYPE_THR), $employee),
        bupotItem(bupotRun($branch, 4), $employee),
        bupotItem(bupotRun($other, 3), $employee),
        bupotItem(bupotRun($branch, 3, PayrollRun::STATUS_REVERSED, PayrollRun::TYPE_REGULAR), $employee),
        bupotItem($approvedRun, bupotEmployee('Tono Wijaya'), ['coretax_export_batch_id' => $claimedElsewhere->id]),
    ];

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);

    // Siti (1 item) + karyawan utama (bonus + off-cycle digabung) = 2 baris.
    expect($batch->record_count)->toBe(2);

    foreach ($good as $item) {
        expect($item->refresh()->coretax_export_status)->toBe('exported');
    }

    foreach ($skipped as $item) {
        expect($item->refresh()->coretax_export_status)->toBe('pending');
    }
});

// ---------------------------------------------------------------------------
// Bulanan CSV
// ---------------------------------------------------------------------------

test('bulanan CSV: awalan formula dinetralkan pada semua karakter berbahaya', function (string $name): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_CSV);
    bupotItem(bupotRun($branch, 3), bupotEmployee($name));

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);
    $csv = bupotFile($batch);
    $rows = bupotCsvRows($csv);

    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($rows)->toHaveCount(2)
        ->and($rows[0][0])->toBe('Nama Penerima')
        ->and($rows[1][0])->toBe("'" . $name)
        ->and($rows[1][1])->toBe(BUPOT_NIK)
        ->and($rows[1][2])->toBe(BUPOT_NPWP)
        ->and($rows[1][11])->toBe('250000.00');

    $download = getJson("/api/coretax-exports/{$batch->ulid}/download")->assertOk();
    expect($download->headers->get('Content-Type'))->toContain('text/csv');
})->with(['=SUM(1+1)', '+cmd|calc', '-2+3', '@HYPERLINK("x")', "\tTabbed", "\rReturned"]);

test('bulanan CSV: nama biasa tidak diberi apostrof dan koma di-quote', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_CSV);
    bupotItem(bupotRun($branch, 3), bupotEmployee('Santoso, Budi'));

    $rows = bupotCsvRows(bupotFile(bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template)));

    expect($rows[1][0])->toBe('Santoso, Budi');
});

// ---------------------------------------------------------------------------
// 1721-A1 tahunan
// ---------------------------------------------------------------------------

test('1721-A1: akumulasi Januari-Desember dan Desember lebih bayar dikeluarkan sebagai lebih bayar', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_A1_XML);
    $employee = bupotEmployee('Dewi Lestari');

    foreach ([1, 2, 3] as $month) {
        bupotItem(bupotRun($branch, $month), $employee, ['pph21_amount' => '300000.00']);
    }
    bupotItem(bupotRun($branch, 12), $employee, ['pph21_amount' => '-100000.00']);
    bupotItem(bupotRun($branch, 12, PayrollRun::STATUS_APPROVED, PayrollRun::TYPE_THR), bupotEmployee('Rudi Hartono'), ['pph21_amount' => '0.00']);

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template, month: 12);

    expect($batch->record_count)->toBe(2);

    $dom = new DOMDocument;
    $dom->loadXML(bupotFile($batch));
    $ns = 'urn:djp:coretax:bupot-1721-a1:2026';
    $values = fn (string $tag): array => array_map(
        fn (DOMNode $node): string => $node->textContent,
        iterator_to_array($dom->getElementsByTagNameNS($ns, $tag)),
    );

    expect($values('NamaPenerima'))->toBe(['Dewi Lestari', 'Rudi Hartono'])
        ->and($values('MasaPerolehanAwal'))->toBe(['1', '12'])
        ->and($values('MasaPerolehanAkhir'))->toBe(['12', '12'])
        ->and($values('PenghasilanBrutoSetahun'))->toBe(['40000000.00', '10000000.00'])
        ->and($values('IuranJhtJpKaryawan'))->toBe(['1200000.00', '300000.00'])
        ->and($values('Pph21DipotongSetahun'))->toBe(['800000.00', '0.00'])
        ->and($values('Pph21LebihBayar'))->toBe(['0.00', '0.00'])
        ->and($values('StatusPph21'))->toBe(['dipotong', 'nihil']);
});

test('1721-A1 produksi tidak mengklaim item sehingga ekspor bulanan produksi masa yang sama tetap berhasil', function (): void {
    $branch = Branch::factory()->create();
    $annual = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_A1_XML);
    $monthly = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $item = bupotItem(bupotRun($branch, 3), bupotEmployee());
    $user = bupotUser($branch, bupotFullPermissions());

    $a1 = bupotExport($user, $branch, $annual, month: 12);

    expect($a1->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($a1->record_count)->toBe(1)
        ->and($item->refresh()->coretax_export_batch_id)->toBeNull()
        ->and($item->coretax_export_status)->toBe('pending');

    $monthlyBatch = bupotExport($user, $branch, $monthly, month: 3);

    expect($monthlyBatch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($monthlyBatch->record_count)->toBe(1)
        ->and($item->refresh()->coretax_export_batch_id)->toBe($monthlyBatch->id)
        ->and($item->coretax_export_status)->toBe('exported');
});

test('gross-up: PenghasilanKenaPajak dan total_dpp_idr memuat gross_up_allowance', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    bupotItem(bupotRun($branch, 3), bupotEmployee(), [
        'tax_calculation_method' => 'gross_up',
        'gross_up_allowance' => '600000.00',
    ]);

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);

    $dom = new DOMDocument;
    $dom->loadXML(bupotFile($batch));
    $value = $dom->getElementsByTagNameNS('urn:djp:coretax:bupot-pph21-bulanan:2026', 'PenghasilanKenaPajak')->item(0)->textContent;

    // 10.000.000 (bruto sudah termasuk gross-up) - 500.000 + premi JKK/JKM/JKN 454.000.
    expect($value)->toBe('9954000.00')
        ->and($batch->total_dpp_idr)->toBe('9954000.00');
});

test('karyawan tanpa profil HR tetap diekspor dengan NIK/NPWP kosong tanpa error', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $employee = Employee::factory()->create(['name' => 'Agus Prasetyo']);
    bupotItem(bupotRun($branch, 3), $employee);

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);

    $dom = new DOMDocument;
    $dom->loadXML(bupotFile($batch));
    $ns = 'urn:djp:coretax:bupot-pph21-bulanan:2026';

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($batch->record_count)->toBe(1)
        ->and($dom->getElementsByTagNameNS($ns, 'NamaPenerima')->item(0)->textContent)->toBe('Agus Prasetyo')
        ->and($dom->getElementsByTagNameNS($ns, 'Nik')->item(0)->textContent)->toBe('')
        ->and($dom->getElementsByTagNameNS($ns, 'Npwp')->item(0)->textContent)->toBe('');
});

test('1721-A1: PPh 21 bersih negatif (terminasi tengah tahun) tampil sebagai lebih bayar', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_A1_XML);
    $employee = bupotEmployee('Agus Pratama');

    bupotItem(bupotRun($branch, 5), $employee, ['pph21_amount' => '100000.00']);
    bupotItem(bupotRun($branch, 6), $employee, ['pph21_amount' => '-350000.00']);

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template, month: 6);

    $dom = new DOMDocument;
    $dom->loadXML(bupotFile($batch));
    $ns = 'urn:djp:coretax:bupot-1721-a1:2026';
    $value = fn (string $tag): string => $dom->getElementsByTagNameNS($ns, $tag)->item(0)->textContent;

    expect($value('MasaPerolehanAwal'))->toBe('5')
        ->and($value('MasaPerolehanAkhir'))->toBe('6')
        ->and($value('Pph21DipotongSetahun'))->toBe('0.00')
        ->and($value('Pph21LebihBayar'))->toBe('250000.00')
        ->and($value('StatusPph21'))->toBe('lebih_bayar')
        ->and($batch->total_tax_idr)->toBe('0.00');
});

// ---------------------------------------------------------------------------
// RBAC
// ---------------------------------------------------------------------------

test('RBAC: coretax_export saja ditolak 403 untuk store, show, download; index menyembunyikan batch payroll', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    bupotItem(bupotRun($branch, 3), bupotEmployee());
    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);

    foreach ([['coretax_export', 'coretax_export.create'],
        ['coretax_export', 'coretax_export.create', 'hr_payroll.export_coretax'],
        ['coretax_export', 'coretax_export.create', 'hr_payroll.view_sensitive'],
    ] as $permissions) {
        Sanctum::actingAs(bupotUser($branch, $permissions), ['*']);

        postJson('/api/coretax-exports', bupotPayload($branch, $template))
            ->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
        getJson("/api/coretax-exports/{$batch->ulid}")->assertForbidden();
        getJson("/api/coretax-exports/{$batch->ulid}/download")->assertForbidden();
        expect(getJson('/api/coretax-exports')->assertOk()->json('data'))->toBe([]);
    }

    expect(CoretaxExportBatch::query()->count())->toBe(1);

    Sanctum::actingAs(bupotUser($branch, bupotFullPermissions()), ['*']);
    expect(getJson('/api/coretax-exports')->assertOk()->json('data'))->toHaveCount(1);
    getJson("/api/coretax-exports/{$batch->ulid}")->assertOk();
});

test('RBAC: pengguna tanpa employee ditolak 403 dan batch tidak tercipta', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    Sanctum::actingAs(User::factory()->create(), ['*']);

    postJson('/api/coretax-exports', bupotPayload($branch, $template))->assertForbidden();
    expect(CoretaxExportBatch::query()->count())->toBe(0);
});

test('izin payroll hanya berlaku untuk jenis bupot 21: ekspor Coretax lain tetap lewat coretax_export', function (): void {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(bupotUser($branch, ['coretax_export', 'coretax_export.create']), ['*']);

    postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => bupotTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML)->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => true,
    ])->assertStatus(202);
});

test('cabang lain ditolak 404 sebelum validasi lain, tanpa oracle keberadaan', function (): void {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    bupotItem(bupotRun($other, 3), bupotEmployee());
    Sanctum::actingAs(bupotUser($branch, bupotFullPermissions()), ['*']);

    postJson('/api/coretax-exports', bupotPayload($other, $template))->assertNotFound();
    postJson('/api/coretax-exports', [...bupotPayload($branch, $template), 'branch_id' => 999999])->assertNotFound();

    $foreign = bupotExport(bupotUser($other, bupotFullPermissions()), $other, $template);
    Sanctum::actingAs(bupotUser($branch, bupotFullPermissions()), ['*']);
    getJson("/api/coretax-exports/{$foreign->ulid}")->assertNotFound();
    getJson("/api/coretax-exports/{$foreign->ulid}/download")->assertNotFound();
});

test('input tidak valid ditolak 422 tanpa 500', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    Sanctum::actingAs(bupotUser($branch, bupotFullPermissions()), ['*']);

    postJson('/api/coretax-exports', [...bupotPayload($branch, $template), 'export_type' => ['bupot_21_a1_xml']])->assertStatus(422);
    postJson('/api/coretax-exports', [...bupotPayload($branch, $template), 'tax_period_month' => ['1']])->assertStatus(422);
    postJson('/api/coretax-exports', [...bupotPayload($branch, $template), 'export_type' => 'bupot_21_a1_xml'])
        ->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.template_type_mismatch');
});

// ---------------------------------------------------------------------------
// Gerbang U6, simulasi, job
// ---------------------------------------------------------------------------

test('produksi ditolak 422 bila template belum U6 atau tidak ada record eligible', function (): void {
    $branch = Branch::factory()->create();
    $user = bupotUser($branch, bupotFullPermissions());
    Sanctum::actingAs($user, ['*']);

    $unapproved = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML, approved: false);
    bupotItem(bupotRun($branch, 3), bupotEmployee());
    postJson('/api/coretax-exports', bupotPayload($branch, $unapproved))
        ->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.template_u6_required');

    $approved = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    postJson('/api/coretax-exports', bupotPayload($branch, $approved, month: 8))
        ->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.no_eligible_records');

    expect(CoretaxExportBatch::query()->count())->toBe(0);
});

test('simulasi lolos tanpa U6, tidak mengklaim item, dan boleh diulang', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML, approved: false);
    $item = bupotItem(bupotRun($branch, 3), bupotEmployee());
    $user = bupotUser($branch, bupotFullPermissions());

    $first = bupotExport($user, $branch, $template, simulation: true);
    $second = bupotExport($user, $branch, $template, simulation: true);

    expect($first->record_count)->toBe(1)
        ->and($second->record_count)->toBe(1)
        ->and($first->consultant_signoff_ref)->toBeNull()
        ->and($item->refresh()->coretax_export_batch_id)->toBeNull()
        ->and($item->coretax_export_status)->toBe('pending');
});

test('batch produksi kedua tidak mengekspor ulang item bulanan yang sudah diklaim', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    bupotItem(bupotRun($branch, 3), bupotEmployee());
    $user = bupotUser($branch, bupotFullPermissions());

    bupotExport($user, $branch, $template);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/coretax-exports', bupotPayload($branch, $template))
        ->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.no_eligible_records');
});

test('job gagal bila pemohon kehilangan izin payroll setelah antre; tidak ada item terklaim', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $item = bupotItem(bupotRun($branch, 3), bupotEmployee());
    $user = bupotUser($branch, bupotFullPermissions());
    Sanctum::actingAs($user, ['*']);

    $ulid = postJson('/api/coretax-exports', bupotPayload($branch, $template))->assertStatus(202)->json('data.ulid');
    $user->employee->permissions()->detach(Permission::query()->where('name', 'hr_payroll.view_sensitive')->value('id'));

    $batch = CoretaxExportBatch::query()->where('ulid', $ulid)->firstOrFail();
    bupotRunJob($batch);

    expect($batch->refresh()->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->storage_path)->toBeNull()
        ->and($item->refresh()->coretax_export_batch_id)->toBeNull();
});

test('job gagal karena U6 dicabut saat antre melepas klaim dan membatalkan transaksi klaim', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $item = bupotItem(bupotRun($branch, 3), bupotEmployee());
    $user = bupotUser($branch, bupotFullPermissions());
    Sanctum::actingAs($user, ['*']);

    $ulid = postJson('/api/coretax-exports', bupotPayload($branch, $template))->assertStatus(202)->json('data.ulid');
    $template->forceFill(['consultant_approved_at' => null])->save();

    $batch = CoretaxExportBatch::query()->where('ulid', $ulid)->firstOrFail();
    bupotRunJob($batch);

    expect($batch->refresh()->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->not->toBeEmpty()
        ->and($item->refresh()->coretax_export_batch_id)->toBeNull();
});

test('dataset: releaseClaims melepas klaim yang belum exported dan mempertahankan yang sudah exported', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $batch = CoretaxExportBatch::factory()->create([
        'branch_id' => $branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'is_simulation' => false,
    ]);
    $claimed = bupotItem(bupotRun($branch, 3), bupotEmployee(), ['coretax_export_batch_id' => $batch->id]);
    $exported = bupotItem(bupotRun($branch, 4), bupotEmployee(), [
        'coretax_export_batch_id' => $batch->id,
        'coretax_export_status' => 'exported',
    ]);

    app(CoretaxBupot21Dataset::class)->releaseClaims($batch);

    expect($claimed->refresh()->coretax_export_batch_id)->toBeNull()
        ->and($exported->refresh()->coretax_export_batch_id)->toBe($batch->id);

    $batch->forceFill(['is_simulation' => true])->save();
    app(CoretaxBupot21Dataset::class)->releaseClaims($batch);
    app(CoretaxBupot21Dataset::class)->markExported($batch);

    expect($exported->refresh()->coretax_export_batch_id)->toBe($batch->id);
});

// ---------------------------------------------------------------------------
// UU PDP
// ---------------------------------------------------------------------------

test('NIK, NPWP, dan nominal gaji individu tidak masuk activity log maupun respons batch', function (): void {
    $branch = Branch::factory()->create();
    $template = bupotTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $run = bupotRun($branch, 3);
    bupotItem($run, bupotEmployee('Siti Aminah'), ['pph21_amount' => '250000.00']);
    bupotItem($run, bupotEmployee('Tono Wijaya'), ['pph21_amount' => '175000.00', 'gross_income' => '12345678.00']);

    $batch = bupotExport(bupotUser($branch, bupotFullPermissions()), $branch, $template);

    $dump = json_encode(DB::table('activity_log')->get()->all());
    $resource = json_encode(getJson("/api/coretax-exports/{$batch->ulid}")->assertOk()->json());

    foreach ([BUPOT_NIK, BUPOT_NPWP, '250000.00', '175000.00', '10000000.00', '12345678.00'] as $secret) {
        expect($dump)->not->toContain($secret)
            ->and($resource)->not->toContain($secret);
    }

    expect($batch->total_tax_idr)->toBe('425000.00')
        ->and($batch->error_message)->toBeNull();
});
