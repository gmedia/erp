<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\User;
use App\Services\DataMigration\MigrationPresetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('data-migration');

/**
 * @return array{company: Company, branch: Branch, user: User}
 */
function cutoverStreamingWorld(bool $defaultCompany = true): array
{
    $company = Company::factory()->create(['is_default' => $defaultCompany]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make(
        $branch->id,
        ['data_migration'],
        ['data_migration.create'],
    );

    return ['company' => $company, 'branch' => $branch, 'user' => $user];
}

function cutoverStreamingFakeDisks(): string
{
    $targetDisk = PromoteChunkedUploadAction::diskFor('migration_cutover_spreadsheet');
    Storage::fake('local');

    if ($targetDisk !== 'local') {
        Storage::fake($targetDisk);
    }

    return $targetDisk;
}

/**
 * @param  list<list<string|int|float|null>>  $rows
 */
function cutoverStreamingXlsxBytes(array $rows): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray($rows, null, 'A1', true);

    $path = tempnam(sys_get_temp_dir(), 'dmxlsx');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate xlsx temp file.');
    }

    try {
        (new XlsxWriter($spreadsheet))->save($path);
        $bytes = (string) file_get_contents($path);
    } finally {
        $spreadsheet->disconnectWorksheets();
        @unlink($path);
    }

    return $bytes;
}

/**
 * @param  list<list<string|null>>  $rows
 */
function cutoverStreamingCsvBytes(array $rows): string
{
    $handle = fopen('php://temp', 'w+b');

    if ($handle === false) {
        throw new RuntimeException('Unable to allocate CSV buffer.');
    }

    try {
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }

        rewind($handle);

        return (string) stream_get_contents($handle);
    } finally {
        fclose($handle);
    }
}

/**
 * @param  array<string, string>  $entries
 */
function cutoverStreamingZipBytes(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'dmzip');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate zip temp file.');
    }

    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($path);

        throw new RuntimeException('Unable to create zip temp file.');
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cutoverStreamingCreateBatch(User $user, string $filename, string $bytes, array $overrides = []): TestResponse
{
    $mime = str_ends_with(strtolower($filename), '.xlsx')
        ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        : 'text/csv';

    $upload = completedChunkedUpload($user, 'migration_cutover_spreadsheet', $filename, $mime, $bytes);

    Sanctum::actingAs($user);

    return postJson('/api/data-migration/batches', array_merge([
        'source_system' => MigrationPresetRegistry::SOURCE_EXCEL_STANDARD,
        'entity_type' => MigrationPresetRegistry::ENTITY_CUSTOMERS,
        'upload_id' => $upload->id,
    ], $overrides));
}

describe('preset catalog & autoMapHeaders', function () {
    it('menyediakan 4 sumber, 8 entity, skema bertipe, template header, dan autoMap deterministik', function () {
        ['user' => $user] = cutoverStreamingWorld();
        Sanctum::actingAs($user);

        $response = getJson('/api/data-migration/presets')
            ->assertOk()
            ->assertJsonCount(4, 'data.source_systems')
            ->assertJsonCount(8, 'data.entity_types');

        expect($response->json('data.source_systems.*.key'))->toBe([
            'accurate',
            'jurnal',
            'odoo',
            'excel_standard',
        ])->and($response->json('data.entity_types.*.key'))->toContain(
            'customers',
            'suppliers',
            'products',
            'gl_opening_balances',
            'open_ar_invoices',
            'open_ap_bills',
            'opening_inventory',
            'fixed_assets',
        );

        $registry = app(MigrationPresetRegistry::class);
        $allTypes = collect($registry->catalog()['entity_types'])
            ->flatMap(fn (array $entity): array => array_column($entity['fields'], 'type'))
            ->unique()
            ->values()
            ->all();

        expect($allTypes)->toContain('string', 'date', 'decimal', 'currency', 'boolean', 'code');

        $accurateAr = $registry->autoMapHeaders(
            ['No Faktur', 'Kode Pelanggan', 'Tanggal Faktur', 'Jatuh Tempo', 'Total', 'Sisa Piutang', 'Kolom Tak Dikenal'],
            MigrationPresetRegistry::SOURCE_ACCURATE,
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        );

        expect($accurateAr['mapping'])->toMatchArray([
            'invoice_number' => 'No Faktur',
            'customer_code' => 'Kode Pelanggan',
            'invoice_date' => 'Tanggal Faktur',
            'due_date' => 'Jatuh Tempo',
            'total_amount' => 'Total',
            'outstanding_amount' => 'Sisa Piutang',
        ])->and($accurateAr['missing_required_fields'])->toBe([])
            ->and($accurateAr['unmapped_headers'])->toBe(['Kolom Tak Dikenal']);

        $jurnalGl = $registry->autoMapHeaders(
            ['Kode Akun', 'Nama Akun', 'Debit', 'Kredit', 'Saldo'],
            MigrationPresetRegistry::SOURCE_JURNAL,
            MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
        );

        expect($jurnalGl['mapping'])->toMatchArray([
            'account_code' => 'Kode Akun',
            'account_name' => 'Nama Akun',
            'debit' => 'Debit',
            'credit' => 'Kredit',
            'balance' => 'Saldo',
        ])->and($jurnalGl['missing_required_fields'])->toBe([]);

        $odooCustomers = $registry->autoMapHeaders(
            ['Customer Code', 'Name', 'Email', 'Phone', 'Tax ID', 'Extra Column'],
            MigrationPresetRegistry::SOURCE_ODOO,
            MigrationPresetRegistry::ENTITY_CUSTOMERS,
        );

        expect($odooCustomers['mapping'])->toMatchArray([
            'customer_code' => 'Customer Code',
            'name' => 'Name',
            'email' => 'Email',
            'phone' => 'Phone',
            'tax_id' => 'Tax ID',
        ])->and($odooCustomers['unmapped_headers'])->toBe(['Extra Column'])
            ->and($odooCustomers['missing_required_fields'])->toBe([]);

        $excelInventory = $registry->autoMapHeaders(
            ['product_code', 'warehouse_code', 'bin_code', 'lot_number', 'serial_number', 'quantity', 'unit_cost', 'total_cost', 'unit_name'],
            MigrationPresetRegistry::SOURCE_EXCEL_STANDARD,
            MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
        );

        expect($excelInventory['mapping'])->toMatchArray([
            'product_code' => 'product_code',
            'warehouse_code' => 'warehouse_code',
            'bin_code' => 'bin_code',
            'lot_number' => 'lot_number',
            'serial_number' => 'serial_number',
            'quantity' => 'quantity',
            'unit_cost' => 'unit_cost',
            'total_cost' => 'total_cost',
            'unit_name' => 'unit_name',
        ])->and($excelInventory['missing_required_fields'])->toBe([]);

        expect($registry->autoMapHeaders(
            ['No Faktur', 'Kode Pelanggan', 'Tanggal Faktur', 'Jatuh Tempo', 'Total', 'Sisa Piutang', 'Kolom Tak Dikenal'],
            MigrationPresetRegistry::SOURCE_ACCURATE,
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        ))->toBe($accurateAr);

        $missingRequired = $registry->autoMapHeaders(
            ['Nama Pelanggan'],
            MigrationPresetRegistry::SOURCE_ACCURATE,
            MigrationPresetRegistry::ENTITY_CUSTOMERS,
        );

        expect($missingRequired['missing_required_fields'])->toBe(['customer_code'])
            ->and($missingRequired['mapping'])->toBe(['name' => 'Nama Pelanggan']);
    });
});

describe('chunked upload promotion & streaming staging', function () {
    it('mempromosikan upload ke disk privat, preview header, dan streaming 2.500 baris CSV dalam chunk 1.000', function () {
        ['company' => $company, 'user' => $user] = cutoverStreamingWorld();
        $targetDisk = cutoverStreamingFakeDisks();

        $rows = [['customer_code', 'name', 'email', 'is_active']];

        for ($i = 1; $i <= 2500; $i++) {
            $name = $i === 10 ? '' : sprintf('Pelanggan Nusantara %04d', $i);
            $code = $i === 2000 ? '' : sprintf('C-%04d', $i);
            $rows[] = [$code, $name, sprintf('pelanggan%04d@example.com', $i), $i % 2 === 0 ? 'true' : 'false'];
        }

        $response = cutoverStreamingCreateBatch($user, 'cutover-pelanggan.csv', cutoverStreamingCsvBytes($rows), [
            'name' => 'Cutover Pelanggan 2027',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.source_system', 'excel_standard')
            ->assertJsonPath('data.entity_type', 'customers')
            ->assertJsonPath('data.detected_headers', ['customer_code', 'name', 'email', 'is_active'])
            ->assertJsonPath('data.auto_map.mapping.customer_code', 'customer_code')
            ->assertJsonPath('data.auto_map.mapping.name', 'name')
            ->assertJsonPath('data.auto_map.missing_required_fields', [])
            ->assertJsonPath('data.column_mapping.customer_code', 'customer_code')
            ->assertJsonPath('data.total_rows', 0);

        $ulid = (string) $response->json('data.ulid');
        $batch = MigrationBatch::query()->where('ulid', $ulid)->firstOrFail();
        $upload = ChunkedUpload::query()->where('purpose', 'migration_cutover_spreadsheet')->latest('id')->firstOrFail();

        expect(Str::isUlid($ulid))->toBeTrue()
            ->and($batch->company_id)->toBe($company->id)
            ->and($batch->source_hash)->toHaveLength(64)
            ->and($batch->promoted_disk)->toBe($targetDisk)
            ->and($upload->status)->toBe(ChunkedUpload::STATUS_USED)
            ->and($upload->promoted_path)->toBe($batch->source_path);

        Storage::disk($targetDisk)->assertExists($batch->source_path);

        postJson("/api/data-migration/batches/{$ulid}/stage", [
            'column_mapping' => [
                'customer_code' => 'customer_code',
                'name' => 'name',
                'email' => 'email',
                'is_active' => 'is_active',
            ],
        ])->assertOk()
            ->assertJsonPath('data.status', 'staged')
            ->assertJsonPath('data.total_rows', 2500)
            ->assertJsonPath('data.valid_rows', 2498)
            ->assertJsonPath('data.invalid_rows', 2)
            ->assertJsonPath('data.error_rows', 2)
            ->assertJsonPath('data.staging_rows_count', 2500);

        expect(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count())->toBe(2500)
            ->and(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->where('status', 'valid')->count())->toBe(2498)
            ->and(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->where('status', 'invalid')->count())->toBe(2);

        $firstRow = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('row_number', 2)
            ->firstOrFail();

        expect($firstRow->normalized_payload['customer_code'])->toBe('C-0001')
            ->and($firstRow->normalized_payload['name'])->toBe('Pelanggan Nusantara 0001')
            ->and($firstRow->normalized_payload['is_active'])->toBeFalse()
            ->and($firstRow->errors)->toBe([]);

        $lastRow = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('row_number', 2501)
            ->firstOrFail();

        expect($lastRow->normalized_payload['customer_code'])->toBe('C-2500');

        getJson("/api/data-migration/batches/{$ulid}/rows?status=invalid&per_page=100")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.status', 'invalid');

        getJson("/api/data-migration/batches/{$ulid}/rows?status=valid&per_page=10")
            ->assertOk()
            ->assertJsonPath('meta.total', 2498)
            ->assertJsonCount(10, 'data');

        expect(Storage::disk($targetDisk)->exists($batch->source_path))->toBeTrue();
    });

    it('streaming XLSX 2.500 baris melewati batas chunk dan menormalkan tanggal/angka Indonesia', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        $rows = [['invoice_number', 'customer_code', 'invoice_date', 'due_date', 'total_amount']];

        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = [
                sprintf('INV-%05d', $i),
                sprintf('C-%04d', $i),
                $i % 2 === 0 ? '15/01/2026' : '2026-01-15',
                '2026-02-15',
                $i === 1 ? '1.250.000,50' : '-250000.00',
            ];
        }

        $create = cutoverStreamingCreateBatch($user, 'cutover-ar.xlsx', cutoverStreamingXlsxBytes($rows), [
            'entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        ])->assertCreated()
            ->assertJsonPath('data.detected_headers.0', 'invoice_number');

        $ulid = (string) $create->json('data.ulid');
        $batch = MigrationBatch::query()->where('ulid', $ulid)->firstOrFail();

        postJson("/api/data-migration/batches/{$ulid}/stage")->assertOk()
            ->assertJsonPath('data.total_rows', 2500)
            ->assertJsonPath('data.valid_rows', 2500)
            ->assertJsonPath('data.invalid_rows', 0);

        expect(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count())->toBe(2500);

        $row1 = MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->where('row_number', 2)->firstOrFail();
        $row2 = MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->where('row_number', 3)->firstOrFail();

        expect($row1->normalized_payload['invoice_date'])->toBe('2026-01-15')
            ->and($row1->normalized_payload['total_amount'])->toBe('1250000.50')
            ->and($row2->normalized_payload['invoice_date'])->toBe('2026-01-15')
            ->and($row2->normalized_payload['total_amount'])->toBe('-250000')
            ->and($row2->normalized_payload['due_date'])->toBe('2026-02-15');
    });

    it('menolak token upload dengan purpose salah atau sudah dipakai', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        Sanctum::actingAs($user);

        $wrongPurpose = completedChunkedUpload($user, 'test', 'cutover.csv', 'text/csv', "customer_code,name\nC-1,Alpha\n");
        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $wrongPurpose->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_id');

        $created = cutoverStreamingCreateBatch($user, 'cutover-token.csv', "customer_code,name\nC-1,Alpha\n")->assertCreated();
        $upload = ChunkedUpload::query()->where('promoted_path', '!=', null)->latest('id')->firstOrFail();

        expect($created->json('data.ulid'))->not->toBeEmpty();

        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $upload->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_id');
    });
});

describe('formula neutralization & negative decimals', function () {
    it('menetralkan prefix formula pada field teks tanpa merusak angka negatif desimal', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        $csv = cutoverStreamingCsvBytes([
            ['customer_code', 'name', 'email', 'phone', 'address', 'credit_limit', 'is_active'],
            [
                'C-9001',
                "=CMD|'/C calc'!A0",
                '+HYPERLINK("http://example.com")',
                "\t=1+1",
                '@SUM(A1:A2)',
                '-250000.00',
                'true',
            ],
        ]);

        $create = cutoverStreamingCreateBatch($user, 'formula.csv', $csv)->assertCreated();
        $ulid = (string) $create->json('data.ulid');

        postJson("/api/data-migration/batches/{$ulid}/stage")->assertOk()
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.invalid_rows', 0);

        $batch = MigrationBatch::query()->where('ulid', $ulid)->firstOrFail();
        $row = MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->firstOrFail();
        $normalized = $row->normalized_payload;
        $payload = $row->payload;

        expect($normalized['name'])->toBe("'=CMD|'/C calc'!A0")
            ->and($normalized['email'])->toBe("'+HYPERLINK(\"http://example.com\")")
            ->and($normalized['phone'])->toBe("'\t=1+1")
            ->and($normalized['address'])->toBe("'@SUM(A1:A2)")
            ->and($normalized['credit_limit'])->toBe('-250000.00')
            ->and($normalized['is_active'])->toBeTrue()
            ->and($payload['name'])->toBe("'=CMD|'/C calc'!A0")
            ->and($payload['credit_limit'])->toBe('-250000.00');
    });

    it('tidak mengeksekusi formula XLSX dan menandai formula pada kolom angka sebagai invalid', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        $xlsx = cutoverStreamingXlsxBytes([
            ['customer_code', 'name', 'credit_limit'],
            ['C-9002', '=1+1', '-250000.00'],
            ['C-9003', 'Pelanggan Formula', '=SUM(1,2)'],
        ]);

        $create = cutoverStreamingCreateBatch($user, 'formula.xlsx', $xlsx)->assertCreated();
        $ulid = (string) $create->json('data.ulid');

        postJson("/api/data-migration/batches/{$ulid}/stage")->assertOk()
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.invalid_rows', 1);

        $batch = MigrationBatch::query()->where('ulid', $ulid)->firstOrFail();
        $validRow = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('row_number', 2)
            ->firstOrFail();
        $invalidRow = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('row_number', 3)
            ->firstOrFail();

        expect($validRow->status)->toBe('valid')
            ->and($validRow->normalized_payload['name'])->toBe("'=1+1")
            ->and($validRow->normalized_payload['name'])->not->toBe('2')
            ->and($validRow->normalized_payload['credit_limit'])->toBe('-250000')
            ->and($invalidRow->status)->toBe('invalid')
            ->and($invalidRow->validation_errors)->toHaveKey('credit_limit');
    });
});

describe('arsip berbahaya, idempotensi staging, dan status terkunci', function () {
    it('menolak .xls legacy, zip traversal, dan XXE sebelum PhpSpreadsheet membuka arsip', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();
        Sanctum::actingAs($user);

        $xlsUpload = completedChunkedUpload(
            $user,
            'migration_cutover_spreadsheet',
            'cutover.xls',
            'text/csv',
            "customer_code,name\nC-1,Alpha\n",
        );

        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $xlsUpload->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_id');

        expect($xlsUpload->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED)
            ->and($xlsUpload->fresh()->used_at)->toBeNull();

        $traversalUpload = completedChunkedUpload(
            $user,
            'migration_cutover_spreadsheet',
            'cutover.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            cutoverStreamingZipBytes([
                '../evil.xml' => '<?xml version="1.0"?><worksheet/>',
            ]),
        );

        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $traversalUpload->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_id');

        expect($traversalUpload->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        $xxeUpload = completedChunkedUpload(
            $user,
            'migration_cutover_spreadsheet',
            'cutover.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            cutoverStreamingZipBytes([
                '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
                'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet/>',
            ]),
        );

        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $xxeUpload->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_id');

        expect(MigrationBatch::query()->count())->toBe(0);
    });

    it('re-stage idempoten mengganti mapping dan menolak 422 untuk status committing/committed/rolled_back', function () {
        ['user' => $user] = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        $csv = cutoverStreamingCsvBytes([
            ['customer_code', 'name', 'email'],
            ['C-1', 'Alpha', 'alpha@example.com'],
            ['C-2', 'Beta', 'beta@example.com'],
        ]);

        $create = cutoverStreamingCreateBatch($user, 'restage.csv', $csv)->assertCreated();
        $ulid = (string) $create->json('data.ulid');

        postJson("/api/data-migration/batches/{$ulid}/stage")->assertOk()
            ->assertJsonPath('data.total_rows', 2)
            ->assertJsonPath('data.valid_rows', 2);

        $batch = MigrationBatch::query()->where('ulid', $ulid)->firstOrFail();
        $originalRowCount = MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count();

        postJson("/api/data-migration/batches/{$ulid}/stage", [
            'column_mapping' => [
                'customer_code' => 'customer_code',
                'name' => 'email',
                'email' => 'email',
            ],
        ])->assertOk()
            ->assertJsonPath('data.valid_rows', 2)
            ->assertJsonPath('data.column_mapping.name', 'email');

        expect(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count())->toBe($originalRowCount);

        $updatedRow = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('row_number', 2)
            ->firstOrFail();

        expect($updatedRow->normalized_payload['name'])->toBe('alpha@example.com');

        postJson("/api/data-migration/batches/{$ulid}/stage", [
            'column_mapping' => [
                'customer_code' => 'customer_code',
                'email' => 'email',
            ],
        ])->assertOk()
            ->assertJsonPath('data.valid_rows', 0)
            ->assertJsonPath('data.invalid_rows', 2);

        expect(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count())->toBe(2)
            ->and(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->where('status', 'invalid')->count())->toBe(2);

        foreach (['committing', 'committed', 'rolled_back'] as $status) {
            $batch->update(['status' => $status]);

            postJson("/api/data-migration/batches/{$ulid}/stage")->assertUnprocessable()
                ->assertJsonValidationErrors('status');
        }

        expect(MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->count())->toBe(2);
    });
});

describe('ULID route key, izin, dan isolasi perusahaan', function () {
    it('mengembalikan 404 untuk id numerik, 403 lintas perusahaan, dan memfilter daftar per perusahaan', function () {
        $worldA = cutoverStreamingWorld(true);
        $worldB = cutoverStreamingWorld(false);
        cutoverStreamingFakeDisks();

        $createA = cutoverStreamingCreateBatch($worldA['user'], 'company-a.csv', "customer_code,name\nC-A1,Alpha\n")->assertCreated();
        $ulidA = (string) $createA->json('data.ulid');
        $batchA = MigrationBatch::query()->where('ulid', $ulidA)->firstOrFail();

        $batchB = MigrationBatch::query()->create([
            'company_id' => $worldB['company']->id,
            'created_by' => $worldB['user']->id,
            'name' => 'Batch Perusahaan B',
            'status' => MigrationBatch::STATUS_STAGED,
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
        ]);

        Sanctum::actingAs($worldA['user']);

        getJson('/api/data-migration/batches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ulidA);

        getJson("/api/data-migration/batches/{$ulidA}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $ulidA);

        getJson("/api/data-migration/batches/{$batchA->id}")->assertNotFound();
        getJson('/api/data-migration/batches/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

        getJson("/api/data-migration/batches/{$batchB->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        getJson("/api/data-migration/batches/{$batchB->ulid}/rows")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson("/api/data-migration/batches/{$batchB->ulid}/stage")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('menegakkan permission data_migration dan data_migration.create', function () {
        $world = cutoverStreamingWorld();
        cutoverStreamingFakeDisks();

        $viewer = CreatesBranchScopedUser::make($world['branch']->id, ['data_migration'], []);
        Sanctum::actingAs($viewer);

        getJson('/api/data-migration/presets')->assertOk();

        $upload = completedChunkedUpload(
            $viewer,
            'migration_cutover_spreadsheet',
            'cutover.csv',
            'text/csv',
            "customer_code,name\nC-1,Alpha\n",
        );

        postJson('/api/data-migration/batches', [
            'source_system' => 'excel_standard',
            'entity_type' => 'customers',
            'upload_id' => $upload->id,
        ])->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

        $noPermission = CreatesBranchScopedUser::make($world['branch']->id, [], []);
        Sanctum::actingAs($noPermission);

        getJson('/api/data-migration/presets')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
    });
});
