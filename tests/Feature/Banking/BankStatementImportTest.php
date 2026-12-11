<?php

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Banking\CustomFixedBankStatementParser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('banking');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->company = Company::factory()->create(['is_default' => true]);
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->user = createTestUserWithPermissions([
        'bank_reconciliation',
        'bank_reconciliation.edit',
        'bank_reconciliation.delete',
        'account',
        'account.delete',
        'view_all_branches',
    ]);

    Employment::factory()->create([
        'employee_id' => $this->user->employee->id,
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'is_current' => true,
    ]);

    Sanctum::actingAs($this->user, ['*']);

    $this->account = Account::factory()->create();
    $this->reconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => FiscalYear::factory()->create(['status' => 'open'])->id,
        'status' => 'in_progress',
    ]);
});

/**
 * Upload chunk yang sudah complete untuk impor statement.
 */
function bsiUpload(User $user, string $csv, string $purpose = 'bank_statement_import'): ChunkedUpload
{
    return completedChunkedUpload($user, $purpose, 'statement.csv', 'text/plain', $csv);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function bsiPayload(ChunkedUpload $upload, array $payload = []): array
{
    return ['upload_id' => $upload->id, ...$payload];
}

test('imports a standard csv statement via chunked upload with BCMath totals and private promotion', function () {
    $csv = "date,description,reference,debit,credit,balance\n"
        . "2026-01-02,Opening deposit,DEP-1,0,5000.00,5000.00\n"
        . "2026-01-03,Office supplies,EXP-1,1250.50,0,3749.50\n"
        . "2026-01-04,Client payment,DEP-2,0,250.25,3999.75\n";

    $upload = bsiUpload($this->user, $csv);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports", bsiPayload($upload, [
        'driver' => 'standard_csv',
        'options' => [
            'mapping' => [
                'date' => 'date',
                'description' => 'description',
                'reference' => 'reference',
                'debit' => 'debit',
                'credit' => 'credit',
                'balance' => 'balance',
            ],
        ],
    ]))
        ->assertCreated()
        ->assertJsonPath('data.imported_rows_count', 3)
        ->assertJsonPath('data.skipped_duplicates_count', 0)
        ->assertJsonPath('data.total_debit', '1250.50')
        ->assertJsonPath('data.total_credit', '5250.25');

    expect(BankStatementImport::count())->toBe(1)
        ->and(BankStatementLine::count())->toBe(3);

    $import = BankStatementImport::query()->firstOrFail();

    expect($import->file_path)->toStartWith('banking/statements/')
        ->and(Storage::disk('local')->exists($import->file_path))->toBeTrue()
        ->and(Storage::disk('local')->exists('tmp/uploads/' . $upload->id))->toBeFalse();

    $line = BankStatementLine::query()->where('reference_number', 'EXP-1')->firstOrFail();

    expect($line->debit_amount)->toBe('1250.50')
        ->and($line->credit_amount)->toBe('0.00')
        ->and($line->net_amount)->toBe('-1250.50')
        ->and($line->running_balance)->toBe('3749.50')
        ->and(strlen($line->line_hash))->toBe(64);
});

test('imports through the real chunked upload api flow', function () {
    $csv = "date,description,amount\n2026-01-02,Bank fee,-10.00\n";

    $created = postJson('/api/uploads', [
        'purpose' => 'bank_statement_import',
        'file_name' => 'statement.csv',
        'file_size' => strlen($csv),
    ])->assertCreated()->json('data');

    $uploadId = (string) $created['upload_id'];
    $chunkSize = (int) config('uploads.chunk_size');

    for ($index = 0; $index < (int) $created['total_chunks']; $index++) {
        putJson("/api/uploads/{$uploadId}/chunks/{$index}", [
            'chunk' => UploadedFile::fake()->createWithContent(
                "chunk-{$index}",
                substr($csv, $index * $chunkSize, $chunkSize),
            ),
        ])->assertOk();
    }

    postJson("/api/uploads/{$uploadId}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed');

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports", [
        'upload_id' => $uploadId,
    ])
        ->assertCreated()
        ->assertJsonPath('data.imported_rows_count', 1)
        ->assertJsonPath('data.total_debit', '10.00')
        ->assertJsonPath('data.total_credit', '0.00');

    expect(BankStatementLine::count())->toBe(1)
        ->and(BankStatementLine::query()->firstOrFail()->running_balance)->toBeNull();
});

test('re-importing an overlapping statement skips duplicate lines idempotently', function () {
    $firstCsv = "date,description,reference,debit,credit\n"
        . "2026-01-02,Opening deposit,DEP-1,0,5000.00\n"
        . "2026-01-03,Office supplies,EXP-1,1250.50,0\n";

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $firstCsv)),
    )->assertCreated()->assertJsonPath('data.imported_rows_count', 2);

    $overlapCsv = "date,description,reference,debit,credit\n"
        . "2026-01-02,Opening deposit,DEP-1,0,5000.00\n"
        . "2026-01-03,Office supplies,EXP-1,1250.50,0\n"
        . "2026-01-04,Client payment,DEP-2,0,250.25\n";

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $overlapCsv)),
    )
        ->assertCreated()
        ->assertJsonPath('data.imported_rows_count', 1)
        ->assertJsonPath('data.skipped_duplicates_count', 2)
        ->assertJsonPath('data.total_debit', '0.00')
        ->assertJsonPath('data.total_credit', '250.25');

    expect(BankStatementImport::count())->toBe(2)
        ->and(BankStatementLine::count())->toBe(3)
        ->and(BankStatementLine::query()->where('reference_number', 'DEP-1')->count())->toBe(1);
});

test('imports identical rows in one file using occurrence index and skips them on re-import', function () {
    $csv = "date,description,amount\n"
        . "2026-01-02,Identical fee,-10.00\n"
        . "2026-01-02,Identical fee,-10.00\n";

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $csv)),
    )->assertCreated()->assertJsonPath('data.imported_rows_count', 2);

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $csv)),
    )
        ->assertCreated()
        ->assertJsonPath('data.imported_rows_count', 0)
        ->assertJsonPath('data.skipped_duplicates_count', 2);

    expect(BankStatementLine::count())->toBe(2);
});

test('strips a UTF-8 BOM and auto-detects a semicolon delimiter with signed amounts', function () {
    $csv = "\xEF\xBB\xBFdate;description;amount\n2026-01-02;Bank fee;-10.00\n";

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $csv)),
    )
        ->assertCreated()
        ->assertJsonPath('data.imported_rows_count', 1)
        ->assertJsonPath('data.total_debit', '10.00')
        ->assertJsonPath('data.total_credit', '0.00');

    $line = BankStatementLine::query()->firstOrFail();

    expect($line->debit_amount)->toBe('10.00')
        ->and($line->credit_amount)->toBe('0.00')
        ->and($line->net_amount)->toBe('-10.00');
});

test('rejects a malformed numeric amount with 422 and restores the upload token', function () {
    $csv = "date,description,amount\n2026-01-02,Bank fee,not-a-number\n";
    $upload = bsiUpload($this->user, $csv);

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload),
    )->assertUnprocessable()->assertJsonValidationErrors('upload_id');

    expect(BankStatementImport::count())->toBe(0)
        ->and(BankStatementLine::count())->toBe(0);

    $upload->refresh();

    expect($upload->status)->toBe(ChunkedUpload::STATUS_COMPLETED)
        ->and($upload->used_at)->toBeNull();
});

test('rejects an upload token with the wrong purpose', function () {
    $upload = bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n", 'import_spreadsheet');

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload),
    )->assertUnprocessable()->assertJsonValidationErrors('upload_id');

    expect(BankStatementImport::count())->toBe(0);
});

test('rejects an upload token owned by another user', function () {
    $other = createTestUserWithPermissions(['bank_reconciliation']);
    $upload = bsiUpload($other, "date,description,amount\n2026-01-02,Fee,10\n");

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload),
    )->assertUnprocessable()->assertJsonValidationErrors('upload_id');

    expect(BankStatementImport::count())->toBe(0);
});

test('rejects a cross-company bank reconciliation ulid with 404', function () {
    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $foreign = BankReconciliation::factory()->create([
        'account_id' => Account::factory()->create()->id,
        'branch_id' => $otherBranch->id,
        'fiscal_year_id' => FiscalYear::factory()->create(['status' => 'open'])->id,
        'status' => 'in_progress',
    ]);

    $upload = bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n");

    postJson("/api/bank-reconciliations/{$foreign->ulid}/statement-imports", bsiPayload($upload))
        ->assertNotFound();

    getJson("/api/bank-reconciliations/{$foreign->ulid}/statement-lines")
        ->assertNotFound();

    expect(BankStatementImport::count())->toBe(0);
});

test('rejects imports into a completed reconciliation', function () {
    $this->reconciliation->update(['status' => 'completed']);
    $upload = bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n");

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload),
    )->assertUnprocessable()->assertJsonValidationErrors('status');

    expect(BankStatementImport::count())->toBe(0);
});

test('lists imported statement lines with id and ulid', function () {
    $csv = "date,description,amount\n"
        . "2026-01-02,Fee,10.00\n"
        . "2026-01-03,Deposit,-25.50\n";

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, $csv)),
    )->assertCreated();

    getJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonStructure([
            'data' => [[
                'id',
                'ulid',
                'transaction_date',
                'debit_amount',
                'credit_amount',
                'net_amount',
                'running_balance',
                'line_hash',
                'match_status',
            ]],
        ]);
});

test('imports through a custom bank statement parser driver registered in config', function () {
    config()->set('banking.statement_drivers.custom_fixed', CustomFixedBankStatementParser::class);

    $upload = bsiUpload($this->user, 'custom driver payload');

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload, ['driver' => 'custom_fixed']),
    )
        ->assertCreated()
        ->assertJsonPath('data.driver', 'custom_fixed')
        ->assertJsonPath('data.imported_rows_count', 1)
        ->assertJsonPath('data.total_debit', '0.00')
        ->assertJsonPath('data.total_credit', '100.00');

    expect(BankStatementLine::query()->firstOrFail()->description)->toBe('Custom driver row');
});

test('rejects an amount that exceeds the decimal(18,2) column capacity with 422', function () {
    $csv = "date,description,amount\n2026-01-02,Oversized,12345678901234567.00\n";
    $upload = bsiUpload($this->user, $csv);

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload($upload),
    )->assertUnprocessable()->assertJsonValidationErrors('upload_id');

    expect(BankStatementImport::count())->toBe(0)
        ->and(BankStatementLine::count())->toBe(0);
});

test('rejects an empty payload to a cross-company ulid with 404 before validation', function () {
    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $foreign = BankReconciliation::factory()->create([
        'account_id' => Account::factory()->create()->id,
        'branch_id' => $otherBranch->id,
        'fiscal_year_id' => FiscalYear::factory()->create(['status' => 'open'])->id,
        'status' => 'in_progress',
    ]);

    postJson("/api/bank-reconciliations/{$foreign->ulid}/statement-imports", [])
        ->assertNotFound();
});

test('blocks deleting a bank reconciliation that has statement imports', function () {
    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n")),
    )->assertCreated();

    deleteJson("/api/bank-reconciliations/{$this->reconciliation->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'bank_reconciliation.has_statement_imports');

    expect(BankReconciliation::query()->whereKey($this->reconciliation->id)->exists())->toBeTrue();
});

test('blocks changing the bank account after statement imports exist', function () {
    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n")),
    )->assertCreated();

    putJson("/api/bank-reconciliations/{$this->reconciliation->ulid}", [
        'account_id' => Account::factory()->create()->id,
        'fiscal_year_id' => $this->reconciliation->fiscal_year_id,
        'reconciliation_date' => $this->reconciliation->reconciliation_date->format('Y-m-d'),
        'period_start' => $this->reconciliation->period_start->format('Y-m-d'),
        'period_end' => $this->reconciliation->period_end->format('Y-m-d'),
        'statement_balance' => (string) $this->reconciliation->statement_balance,
        'book_balance' => (string) $this->reconciliation->book_balance,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'bank_reconciliation.account_locked');
});

test('blocks deleting an account that has bank statement imports', function () {
    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-imports",
        bsiPayload(bsiUpload($this->user, "date,description,amount\n2026-01-02,Fee,10\n")),
    )->assertCreated();

    deleteJson("/api/accounts/{$this->account->id}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'account.has_bank_statement_imports');
});
