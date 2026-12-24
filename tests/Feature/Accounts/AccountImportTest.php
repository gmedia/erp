<?php

use App\Imports\AccountImport;
use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\JournalEntryLine;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class)->group('accounts');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->user = createTestUserWithPermissions(['account', 'account.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->version = CoaVersion::factory()->create(['status' => 'active']);
    $this->group = importTestAccount(['code' => 'A-100', 'name' => 'Aset Lancar', 'level' => 2]);
    importTestAccount(['code' => 'A-110', 'name' => 'Kas', 'level' => 3, 'parent_id' => $this->group->id]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function importTestAccount(array $attributes): Account
{
    return Account::factory()->create([
        'coa_version_id' => test()->version->id,
        'type' => 'asset',
        'normal_balance' => 'debit',
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function accountImportRow(array $overrides = []): array
{
    return [
        'code' => 'A-120',
        'name' => 'Piutang Karyawan',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'parent_code' => 'A-100',
        'sub_type' => 'current_asset',
        'is_active' => 'yes',
        'is_cash_flow' => 'no',
        'description' => null,
        ...$overrides,
    ];
}

/**
 * Impor lewat berkas .xlsx asli: angka tetap menjadi sel angka, teks dibaca apa adanya.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function importAccounts(array $rows, ?User $user = null): TestResponse
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([array_keys(AccountImport::columns()), ...array_map(array_values(...), $rows)], null, 'A1', true);
    ob_start();
    (new Xlsx($spreadsheet))->save('php://output');
    $upload = completedChunkedUpload($user ?? test()->user, 'import_spreadsheet', 'akun.xlsx', 'application/zip', (string) ob_get_clean());

    return test()->postJson('/api/accounts/import', ['upload_id' => $upload->id, 'coa_version_id' => test()->version->id]);
}

test('imports accounts under existing parents and parents from earlier rows', function () {
    importAccounts([
        accountImportRow(),
        // Kode angka terbaca sebagai angka; pilihan tidak membedakan huruf besar/kecil.
        accountImportRow(['code' => 60000, 'name' => 'Beban', 'type' => 'Expense', 'parent_code' => null, 'sub_type' => null, 'is_active' => null, 'is_cash_flow' => null]),
        accountImportRow(['code' => 61000, 'name' => 'Beban Kantor', 'type' => 'expense', 'parent_code' => 60000, 'sub_type' => null]),
        accountImportRow(['code' => 61100, 'name' => 'Potongan', 'type' => 'expense', 'normal_balance' => 'credit', 'parent_code' => 61000, 'sub_type' => null, 'is_active' => false, 'is_cash_flow' => true]),
    ])->assertOk()->assertExactJson(['imported' => 4, 'skipped' => 0, 'errors' => []]);

    $tree = Account::query()->with('parent')->whereIn('code', ['A-120', '60000', '61000', '61100'])->orderBy('id')->get()
        ->map(fn (Account $account): array => [
            $account->code, $account->parent?->code, $account->level, $account->type, $account->normal_balance, $account->is_active, $account->is_cash_flow,
        ])->all();

    expect($tree)->toBe([
        ['A-120', 'A-100', 3, 'asset', 'debit', true, false],
        ['60000', null, 1, 'expense', 'debit', true, false],
        ['61000', '60000', 2, 'expense', 'debit', true, false],
        ['61100', '61000', 3, 'expense', 'credit', false, true],
    ])
        ->and(Account::query()->where('code', 'A-120')->sole()->only(['coa_version_id', 'sub_type', 'description']))
        ->toBe(['coa_version_id' => $this->version->id, 'sub_type' => 'current_asset', 'description' => null]);
});

test('imports accounts from a csv file', function () {
    $csv = implode("\n", [
        implode(';', array_keys(AccountImport::columns())),
        implode(';', accountImportRow(['code' => '0120', 'description' => '=1+1'])),
    ]);
    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'akun.csv', 'text/plain', $csv);

    $this->postJson('/api/accounts/import', ['upload_id' => $upload->id, 'coa_version_id' => $this->version->id])
        ->assertOk()
        ->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    // Nol di depan tetap ada dan rumus menjadi teks biasa.
    expect(Account::query()->where('code', '0120')->sole()->description)->toBe("'=1+1");
});

test('downloads a blank xlsx template with the import columns', function () {
    $response = $this->get('/api/accounts/import/template')->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'account-template-');

    try {
        file_put_contents($path, $response->getContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
    } finally {
        @unlink($path);
    }

    expect($rows)->toBe([array_keys(AccountImport::columns())])
        ->and($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="accounts-import-template.xlsx"');
});

test('an invalid row is skipped and reported on its column', function (array $overrides, string $field) {
    $response = importAccounts([accountImportRow($overrides), accountImportRow(['code' => 'A-130'])])
        ->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 1])
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.row', 2)
        ->assertJsonPath('errors.0.field', $field);

    expect($response->json('errors.0.message'))->not->toContain('SQLSTATE')->not->toContain('import_rows.')
        ->and(Account::query()->orderBy('code')->pluck('code')->all())->toBe(['A-100', 'A-110', 'A-130']);
})->with([
    'missing code' => [['code' => null], 'code'],
    'missing name' => [['name' => null], 'name'],
    'missing type' => [['type' => null], 'type'],
    'unknown type' => [['type' => 'aset'], 'type'],
    'missing normal balance' => [['normal_balance' => null], 'normal_balance'],
    'unknown normal balance' => [['normal_balance' => 'minus'], 'normal_balance'],
    'unknown sub type' => [['sub_type' => 'lancar'], 'sub_type'],
    'unknown active flag' => [['is_active' => 'aktif'], 'is_active'],
    'unknown parent' => [['parent_code' => 'A-999'], 'parent_code'],
    'its own parent' => [['parent_code' => 'A-120'], 'parent_code'],
    'type differs from the parent' => [['type' => 'liability', 'sub_type' => null], 'type'],
]);

test('a parent must come before its children, and children of a rejected parent are rejected', function () {
    importAccounts([
        accountImportRow(['code' => 'A-210', 'parent_code' => 'A-200']),
        accountImportRow(['code' => 'A-200', 'parent_code' => null]),
        accountImportRow(['code' => 'A-300', 'name' => null]),
        accountImportRow(['code' => 'A-310', 'parent_code' => 'A-300']),
    ])->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 3])
        ->assertJsonPath('errors.0', ['row' => 2, 'field' => 'parent_code', 'message' => "Parent account 'A-200' not found. Put it in an earlier row or create it first."])
        ->assertJsonPath('errors.1.row', 4)
        ->assertJsonPath('errors.2', ['row' => 5, 'field' => 'parent_code', 'message' => "Parent account 'A-300' not found. Put it in an earlier row or create it first."]);
});

test('accounts and parents of another coa version are not used', function () {
    $otherVersion = CoaVersion::factory()->create();
    $foreign = importTestAccount(['coa_version_id' => $otherVersion->id, 'code' => 'A-120', 'name' => 'Versi Lain']);
    $before = $foreign->fresh()->getAttributes();

    importAccounts([
        accountImportRow(),
        accountImportRow(['code' => 'A-131', 'parent_code' => 'B-100']),
    ])->assertOk()->assertJson(['imported' => 1, 'skipped' => 1])->assertJsonPath('errors.0.field', 'parent_code');

    expect($foreign->fresh()->getAttributes())->toBe($before);
});

test('duplicate codes are rejected without overwriting', function () {
    $before = $this->group->fresh()->getAttributes();

    importAccounts([
        accountImportRow(),
        accountImportRow(['code' => 'a-120', 'name' => 'Baris Kedua']),
        accountImportRow(['code' => 'A-100', 'name' => 'Nama Pengganti', 'parent_code' => null]),
    ])->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 2, 'errors' => [
        ['row' => 3, 'field' => 'code', 'message' => "code 'a-120' already appears in an earlier row of this file."],
        ['row' => 4, 'field' => 'code', 'message' => "code 'A-100' is already used in this COA version."],
    ]]);

    expect($this->group->fresh()->getAttributes())->toBe($before)
        ->and(Account::query()->count())->toBe(3);
});

test('an account that receives journals cannot become a parent', function (Closure $makeParent) {
    $parent = $makeParent();
    $before = $parent->fresh()->getAttributes();

    importAccounts([accountImportRow(['parent_code' => $parent->code])])
        ->assertOk()
        ->assertExactJson(['imported' => 0, 'skipped' => 1, 'errors' => [[
            'row' => 2,
            'field' => 'parent_code',
            'message' => "Account '{$parent->code}' is used by journals or system settings, so it cannot become a parent account.",
        ]]]);

    expect($parent->fresh()->getAttributes())->toBe($before)
        ->and($parent->children()->exists())->toBeFalse();
})->with([
    'journal lines' => [function (): Account {
        $account = importTestAccount(['code' => 'A-150']);
        JournalEntryLine::factory()->create(['account_id' => $account->id]);

        return $account;
    }],
    'control account posted to by code' => [fn (): Account => importTestAccount(['code' => '11200'])],
    'account chosen in the settings' => [function (): Account {
        $account = importTestAccount(['code' => 'A-160']);
        Setting::query()->updateOrCreate(
            ['key' => 'treasury_petty_cash_default_account_id'],
            ['group' => 'treasury', 'type' => 'integer', 'value' => (string) $account->id],
        );

        return $account;
    }],
]);

test('an existing account that receives no journals can become a parent', function () {
    // Mis. induknya masuk pada impor sebelumnya, sedangkan semua anaknya baru diperbaiki sekarang.
    $parent = importTestAccount(['code' => 'A-200', 'level' => 1]);

    importAccounts([accountImportRow(['code' => 'A-210', 'parent_code' => 'A-200'])])
        ->assertOk()->assertExactJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect($parent->children()->sole()->only(['code', 'level']))->toBe(['code' => 'A-210', 'level' => 2]);
});

test('row errors follow the request locale', function () {
    importTestAccount(['code' => '11200']);
    $this->withHeader('X-Locale', 'id');

    importAccounts([
        accountImportRow(['code' => 'A-100']),
        accountImportRow(['parent_code' => 'A-999']),
        accountImportRow(['type' => 'expense']),
        accountImportRow(['parent_code' => '11200']),
    ])->assertOk()
        ->assertJsonPath('errors.0.message', "code 'A-100' sudah dipakai di versi COA ini.")
        ->assertJsonPath('errors.1.message', "Akun induk 'A-999' tidak ditemukan. Letakkan di baris sebelumnya atau buat lebih dulu.")
        ->assertJsonPath('errors.2.message', "Jenis akun harus sama dengan akun induk 'A-100': asset.")
        ->assertJsonPath('errors.3.message', "Akun '11200' dipakai jurnal atau pengaturan sistem, jadi tidak bisa dijadikan akun induk.");
});

test('import needs an existing coa version', function (mixed $versionId) {
    $csv = implode(',', array_keys(AccountImport::columns()));
    $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'akun.csv', 'text/plain', $csv);

    $this->postJson('/api/accounts/import', ['upload_id' => $upload->id, 'coa_version_id' => $versionId])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['coa_version_id']);

    expect($upload->fresh()->used_at)->toBeNull();
})->with(['missing' => [null], 'unknown' => [999999], 'text' => ['aktif']]);

test('import only accepts an unused upload token', function () {
    $import = fn (array $payload) => $this->postJson('/api/accounts/import', ['coa_version_id' => $this->version->id, ...$payload]);

    foreach ([
        [],
        ['upload_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0'],
        ['file' => UploadedFile::fake()->create('akun.xlsx', 10)],
        ['upload_id' => completedChunkedUpload($this->user, 'company_logo', 'akun.csv', 'text/plain', 'x')->id],
        ['upload_id' => completedChunkedUpload(User::factory()->create(), 'import_spreadsheet', 'akun.csv', 'text/plain', 'x')->id],
    ] as $payload) {
        $import($payload)->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
    }

    $csv = implode(',', array_keys(AccountImport::columns()));
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'akun.csv', 'text/plain', $csv)->id;
    $import(['upload_id' => $token])->assertOk()->assertExactJson(['imported' => 0, 'skipped' => 0, 'errors' => []]);
    $import(['upload_id' => $token])->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);
});

test('import and template need the create permission', function () {
    $viewer = createTestUserWithPermissions(['account']);
    Sanctum::actingAs($viewer, ['*']);

    importAccounts([accountImportRow()], $viewer)->assertForbidden();
    $this->getJson('/api/accounts/import/template')->assertForbidden();
});
