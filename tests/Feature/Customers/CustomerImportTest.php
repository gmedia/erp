<?php

use App\Imports\CustomerImport;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class)->group('customers');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->otherCompany = Company::factory()->create(['is_default' => true]);
    $this->company = Company::factory()->create();
    $this->user = createCompanyUser($this->company, ['customer', 'customer.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->branch = Branch::factory()->create(['name' => 'Cabang Bandung', 'company_id' => $this->company->id]);
    $this->category = CustomerCategory::factory()->create(['name' => 'Grosir']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customerImportRow(array $overrides = []): array
{
    return [
        'name' => 'PT Sinar Mandiri',
        'email' => 'keuangan@sinarmandiri.example.com',
        'phone' => '081234567890',
        'address' => 'Jl. Jenderal Sudirman No. 45',
        'branch' => 'Cabang Bandung',
        'category' => 'Grosir',
        'status' => 'active',
        'credit_limit' => '50000000',
        'payment_terms_days' => '45',
        'notes' => '',
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>|null>  $rows  null = baris kosong
 */
function customerImportCsv(array $rows): string
{
    $lines = [implode(',', array_keys(CustomerImport::columns()))];

    foreach ($rows as $row) {
        $lines[] = $row === null ? '' : implode(',', array_map(
            fn (mixed $value): string => '"' . str_replace('"', '""', (string) $value) . '"',
            $row,
        ));
    }

    return implode("\n", $lines);
}

/**
 * @param  list<array<string, mixed>|null>  $rows
 */
function importCustomersCsv(array $rows, ?User $user = null): TestResponse
{
    $upload = completedChunkedUpload($user ?? test()->user, 'import_spreadsheet', 'pelanggan.csv', 'text/plain', customerImportCsv($rows));

    return test()->postJson('/api/customers/import', ['upload_id' => $upload->id]);
}

test('imports customers from a csv file into the active company', function () {
    importCustomersCsv([customerImportRow()])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    $this->assertDatabaseHas('customers', [
        'company_id' => $this->company->id,
        'name' => 'PT Sinar Mandiri',
        'email' => 'keuangan@sinarmandiri.example.com',
        'phone' => '081234567890',
        'branch_id' => $this->branch->id,
        'category_id' => $this->category->id,
        'status' => 'active',
        'credit_limit' => '50000000.00',
        'payment_terms_days' => 45,
        'notes' => null,
    ]);
});

test('blank optional cells use the table defaults', function () {
    importCustomersCsv([customerImportRow(['phone' => '', 'credit_limit' => '', 'payment_terms_days' => ''])])
        ->assertOk()
        ->assertJson(['imported' => 1, 'errors' => []]);

    expect(Customer::query()->sole()->only(['phone', 'credit_limit', 'payment_terms_days']))
        ->toBe(['phone' => null, 'credit_limit' => '0.00', 'payment_terms_days' => 30]);
});

test('the downloaded template can be filled in and imported', function () {
    $response = $this->get('/api/customers/import/template')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="customers-import-template.xlsx"');

    $path = tempnam(sys_get_temp_dir(), 'customer-template-');

    try {
        file_put_contents($path, $response->getContent());
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();

        $columnFormat = fn (string $column): string => $spreadsheet
            ->getCellXfByIndex((int) $sheet->getColumnDimension($column)->getXfIndex())->getNumberFormat()->getFormatCode();

        expect($sheet->toArray())->toBe([array_keys(CustomerImport::columns())])
            // Kolom telepon berformat teks agar Excel tidak membuang nol di depan.
            ->and($columnFormat('C'))->toBe('@')
            ->and($columnFormat('H'))->toBe('General');

        foreach (array_values(customerImportRow(['credit_limit' => 1500000.5, 'payment_terms_days' => 14])) as $index => $value) {
            is_string($value)
                ? $sheet->setCellValueExplicit([$index + 1, 2], $value, 's')
                : $sheet->setCellValue([$index + 1, 2], $value);
        }

        (new Xlsx($spreadsheet))->save($path);
        $bytes = (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }

    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'pelanggan.xlsx', 'application/zip', $bytes);

    $this->postJson('/api/customers/import', ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(Customer::query()->sole()->only(['company_id', 'phone', 'credit_limit', 'payment_terms_days']))->toBe([
        'company_id' => $this->company->id,
        'phone' => '081234567890',
        'credit_limit' => '1500000.50',
        'payment_terms_days' => 14,
    ]);
});

test('an unfilled template imports nothing without an error', function () {
    importCustomersCsv([])->assertOk()->assertExactJson(['imported' => 0, 'skipped' => 0, 'errors' => []]);
});

test('only the first sheet of a workbook is imported', function () {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([array_keys(customerImportRow()), array_values(customerImportRow())]);
    $spreadsheet->createSheet()->setTitle('Catatan')->fromArray([['name'], ['Catatan internal']]);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'pelanggan.xlsx', 'application/zip', (string) ob_get_clean());

    $this->postJson('/api/customers/import', ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);
});

test('an invalid row is skipped and reported on its column', function (array $overrides, string $field) {
    $response = importCustomersCsv([
        customerImportRow($overrides),
        customerImportRow(['email' => 'pembelian@example.com']),
    ])->assertOk()->assertJson(['imported' => 1, 'skipped' => 1])->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($response->json('errors.0.message'))->not->toContain('SQLSTATE')->not->toContain('import_rows.')
        ->and(Customer::query()->pluck('email')->all())->toBe(['pembelian@example.com']);
})->with([
    'missing name' => [['name' => ''], 'name'],
    'missing email' => [['email' => ''], 'email'],
    'invalid email' => [['email' => 'bukan-email'], 'email'],
    'missing address' => [['address' => ''], 'address'],
    'missing branch' => [['branch' => ''], 'branch'],
    'unknown branch' => [['branch' => 'Cabang Surabaya'], 'branch'],
    'unknown category' => [['category' => 'Eceran'], 'category'],
    'unknown status' => [['status' => 'blocked'], 'status'],
    'credit limit is text' => [['credit_limit' => 'lima juta'], 'credit_limit'],
    'credit limit is negative' => [['credit_limit' => '-1'], 'credit_limit'],
    'credit limit does not fit the column' => [['credit_limit' => '10000000000000'], 'credit_limit'],
    'credit limit is a formula' => [['credit_limit' => '=1+1'], 'credit_limit'],
    'payment terms are fractional' => [['payment_terms_days' => '7.5'], 'payment_terms_days'],
    'phone is too long' => [['phone' => '0812345678901234567890'], 'phone'],
]);

test('row numbers match the file when it contains blank lines', function () {
    importCustomersCsv([customerImportRow(), null, null, customerImportRow(['email' => 'salah'])])
        ->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 1])
        ->assertJsonPath('errors.0.row', 5);
});

test('duplicates within the file and within the active company are rejected without overwriting', function () {
    $existing = Customer::factory()->create([
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'name' => 'CV Karya Pratama',
        'email' => 'admin@karyapratama.example.com',
    ]);

    importCustomersCsv([
        customerImportRow(),
        customerImportRow(['name' => 'Baris Kedua', 'email' => 'KEUANGAN@sinarmandiri.example.com']),
        customerImportRow(['name' => 'Nama Pengganti', 'email' => 'Admin@karyapratama.example.com']),
    ])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 2, 'errors' => [
        [
            'row' => 3,
            'field' => 'email',
            'message' => "email 'KEUANGAN@sinarmandiri.example.com' already appears in an earlier row of this file.",
        ],
        [
            'row' => 4,
            'field' => 'email',
            'message' => "email 'Admin@karyapratama.example.com' is already used in this company.",
        ],
    ]]);

    expect($existing->fresh()->name)->toBe('CV Karya Pratama')
        ->and(Customer::query()->count())->toBe(2);
});

test('row errors follow the request locale', function () {
    $this->withHeader('X-Locale', 'id');

    importCustomersCsv([
        customerImportRow(),
        customerImportRow(),
        customerImportRow(['email' => 'a@example.com', 'branch' => 'Cabang Surabaya']),
        customerImportRow(['email' => 'b@example.com', 'status' => 'blocked']),
        customerImportRow(['email' => '']),
    ])->assertOk()
        ->assertJsonPath('errors.0.message', "email 'keuangan@sinarmandiri.example.com' sudah ada di baris sebelumnya dalam berkas ini.")
        ->assertJsonPath('errors.1.message', "Cabang 'Cabang Surabaya' tidak ditemukan.")
        ->assertJsonPath('errors.2.message', 'status harus salah satu dari: active, inactive.')
        ->assertJsonPath('errors.3.message', 'Kolom email wajib diisi.');

    importCustomersCsv([customerImportRow()])
        ->assertJsonPath('errors.0.message', "email 'keuangan@sinarmandiri.example.com' sudah dipakai di perusahaan ini.");
});

test('a customer of another company with the same email is left untouched', function () {
    $foreignBranch = Branch::factory()->create(['company_id' => $this->otherCompany->id]);
    $foreign = Customer::factory()->create([
        'company_id' => $this->otherCompany->id,
        'branch_id' => $foreignBranch->id,
        'name' => 'PT Milik Perusahaan Lain',
        'email' => 'keuangan@sinarmandiri.example.com',
    ]);
    $before = $foreign->fresh()->getAttributes();

    importCustomersCsv([customerImportRow()])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    expect($foreign->fresh()->getAttributes())->toBe($before)
        ->and(Customer::query()->where('company_id', $this->company->id)->sole()->name)->toBe('PT Sinar Mandiri');
});

test('a branch of another company cannot be referenced', function () {
    Branch::factory()->create(['name' => 'Cabang Medan', 'company_id' => $this->otherCompany->id]);

    importCustomersCsv([customerImportRow(['branch' => 'Cabang Medan'])])
        ->assertOk()
        ->assertJson(['imported' => 0, 'skipped' => 1])
        ->assertJsonPath('errors.0.message', "Branch 'Cabang Medan' not found.");

    expect(Customer::query()->exists())->toBeFalse();
});

test('text that a spreadsheet would run as a formula is neutralized', function () {
    importCustomersCsv([customerImportRow([
        'name' => '=HYPERLINK("https://example.com","Klik")',
        'phone' => '+62 812-3456-7890',
        'notes' => '@SUM(1+1)',
    ])])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    expect(Customer::query()->sole()->only(['name', 'phone', 'notes']))->toBe([
        'name' => '\'=HYPERLINK("https://example.com","Klik")',
        'phone' => '+62 812-3456-7890',
        'notes' => "'@SUM(1+1)",
    ]);
});

test('a database error on one row is reported without its details', function () {
    Customer::creating(function (Customer $customer): void {
        if ($customer->email === 'gagal@example.com') {
            throw new RuntimeException('SQLSTATE[HY000]: detail internal');
        }
    });

    importCustomersCsv([customerImportRow(['email' => 'gagal@example.com']), customerImportRow()])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 1, 'errors' => [
            ['row' => 2, 'field' => '-', 'message' => 'This row could not be saved. Check its values and try again.'],
        ]]);
});

test('a retryable database conflict cancels the whole import and keeps the token usable', function () {
    Customer::creating(function (Customer $customer): void {
        if ($customer->email === 'bentrok@example.com') {
            $conflict = new PDOException('simulated conflict');
            $conflict->errorInfo = ['HY000', 1213, 'simulated conflict'];

            throw new QueryException('mariadb', 'insert into customers', [], $conflict);
        }
    });

    importCustomersCsv([customerImportRow(), customerImportRow(['email' => 'bentrok@example.com'])])->assertConflict();

    expect(Customer::query()->exists())->toBeFalse()
        ->and(ChunkedUpload::query()->sole()->used_at)->toBeNull();
});

test('a zip bomb is rejected before it is opened', function () {
    $path = tempnam(sys_get_temp_dir(), 'customer-bomb-');

    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('0', 5 * 1024 * 1024));
        $zip->close();
        $bytes = (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }

    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'pelanggan.xlsx', 'application/zip', $bytes);

    $this->postJson('/api/customers/import', ['upload_id' => $upload->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id' => __('upload.archive_unsafe')]);
});

test('import only accepts an unused upload token of the user', function () {
    $csv = customerImportCsv([customerImportRow()]);
    $import = fn (array $payload) => $this->postJson('/api/customers/import', $payload);

    $import([])->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
    $import(['file' => UploadedFile::fake()->createWithContent('pelanggan.csv', $csv)])
        ->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
    $import(['upload_id' => completedChunkedUpload(User::factory()->create(), 'import_spreadsheet', 'a.csv', 'text/plain', $csv)->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
    $import(['upload_id' => completedChunkedUpload($this->user, 'company_logo', 'a.csv', 'text/plain', $csv)->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);

    expect(Customer::query()->exists())->toBeFalse();

    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'a.csv', 'text/plain', $csv)->id;
    $import(['upload_id' => $token])->assertOk();
    $import(['upload_id' => $token])->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
});

test('import and template need the create permission', function () {
    $viewer = createCompanyUser($this->company, ['customer']);
    Sanctum::actingAs($viewer, ['*']);

    importCustomersCsv([customerImportRow()], $viewer)->assertForbidden();
    $this->getJson('/api/customers/import/template')->assertForbidden();
});
