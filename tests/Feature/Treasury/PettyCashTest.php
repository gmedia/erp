<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Department;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Support\Database\PublicUlidColumn;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ExpenseCategorySeeder;
use Database\Seeders\PettyCashSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

// Pembatalan memposting jurnal pembalik bertanggal now(); patok ke 2026 agar tetap di COA 2026 fixtur.
beforeEach(fn () => Carbon::setTestNow('2026-03-15 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

/**
 * Setiap test membangun datanya sendiri (mandiri): COA, cabang, dana, dan kategori.
 */
beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->seed(CoaSeeder::class);

    // COA tahun berjalan (2026). Ada dua COA berstatus active (2025 & 2026); akun Treasury hanya di 2026.
    $this->coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    FiscalYear::query()->firstOrCreate(
        ['name' => '2026'],
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open'],
    );

    $this->branch = Branch::factory()->create();
    $this->cashAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '11120')->firstOrFail();
    $this->bankAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '11110')->firstOrFail();
    $this->expenseAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '52000')->firstOrFail();

    $this->user = createTestUserWithPermissions([
        'expense_category', 'expense_category.create', 'expense_category.edit', 'expense_category.delete',
        'petty_cash', 'petty_cash.create', 'petty_cash.edit', 'petty_cash.delete',
        'petty_cash.post', 'petty_cash.cancel',
    ]);
    bindUserToBranch($this->user, $this->branch);
    Sanctum::actingAs($this->user, ['*']);

    // Approver terpisah untuk posting (SoD). Cabang sama agar lolos scope.
    $this->approver = createTestUserWithPermissions(['petty_cash', 'petty_cash.post', 'petty_cash.cancel']);
    bindUserToBranch($this->approver, $this->branch);

    $this->fund = PettyCashFund::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '5000000.00',
        'current_balance' => '0.00',
    ]);

    $this->category = ExpenseCategory::factory()->create([
        'default_account_id' => $this->expenseAccount->id,
        'requires_receipt' => true,
        'max_amount_per_claim' => '1000000.00',
    ]);
});

/**
 * Mengikat user ke cabang lewat Employment aktif. Scope cabang membaca currentEmployment
 * (tabel employments), bukan kolom employees, sehingga pengaturan kolom saja tidak berpengaruh.
 */
function bindUserToBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);
}

/**
 * Membuat transaksi draft lewat API dan mengembalikan ulid-nya.
 *
 * @param  array<string, mixed>  $overrides
 */
function draftTransaction(array $overrides = []): string
{
    $response = postJson('/api/petty-cash-transactions', array_merge([
        'petty_cash_fund_id' => test()->fund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '2000000.00',
        'description' => 'Pengisian awal kas kecil bulan Maret',
        'counterpart_account_id' => test()->bankAccount->id,
    ], $overrides))->assertCreated();

    return (string) $response->json('data.ulid');
}

/**
 * Posting selalu dilakukan oleh approver yang BERBEDA dari pembuat transaksi (SoD, #1036).
 * Pembuat tidak boleh memposting sendiri; itu diuji terpisah.
 *
 * @param  array<string, mixed>  $body
 */
function postTransaction(string $ulid, array $body = [])
{
    Sanctum::actingAs(test()->approver, ['*']);

    return postJson("/api/petty-cash-transactions/{$ulid}/post", $body);
}

/**
 * Membuat berkas kwitansi di chunk store lalu mengembalikan token completed milik $owner.
 * Default pemilik adalah approver, karena /post hanya menerima token milik pengguna yang memposting (B4).
 */
function receiptToken(string $purpose = 'petty_cash_voucher', ?User $owner = null): string
{
    $upload = ChunkedUpload::factory()->completed('application/pdf')->create([
        'user_id' => ($owner ?? test()->approver)->id,
        'purpose' => $purpose,
        'original_name' => 'kwitansi-bbm.pdf',
    ]);

    Storage::disk('local')->put($upload->stored_path, '%PDF-1.4 kwitansi');

    return (string) $upload->id;
}

// --- CRUD kategori beban ---------------------------------------------------

test('expense category CRUD returns ulid and hides numeric id from routes', function () {
    $response = postJson('/api/expense-categories', [
        'code' => 'TOL-JLN',
        'name' => 'Tol Jalan Tol',
        'default_account_id' => $this->expenseAccount->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => '300000.00',
    ])->assertCreated();

    $ulid = $response->json('data.ulid');
    expect($ulid)->toHaveLength(26);

    getJson("/api/expense-categories/{$ulid}")->assertOk()->assertJsonPath('data.code', 'TOL-JLN');

    putJson("/api/expense-categories/{$ulid}", ['name' => 'Tol dan Jembatan'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Tol dan Jembatan');

    deleteJson("/api/expense-categories/{$ulid}")->assertNoContent();
    expect(ExpenseCategory::query()->where('code', 'TOL-JLN')->exists())->toBeFalse();
});

test('fund and transaction lists filter by search term', function () {
    $matching = draftTransaction(['description' => 'Pembelian materai dan perangko']);
    draftTransaction(['description' => 'Bensin kendaraan operasional']);

    $transactions = getJson('/api/petty-cash-transactions?search=materai')->assertOk();
    expect($transactions->json('data'))->toHaveCount(1);
    expect($transactions->json('data.0.ulid'))->toBe($matching);

    getJson('/api/petty-cash-transactions?search=tidak-ada-yang-cocok')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $funds = getJson('/api/petty-cash-funds?search=' . urlencode($this->fund->code))->assertOk();
    expect($funds->json('data'))->toHaveCount(1);

    getJson('/api/petty-cash-funds?search=tidak-ada-yang-cocok')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('expense category numeric id and random ulid return 404', function () {
    getJson("/api/expense-categories/{$this->category->id}/x")->assertNotFound();
    getJson('/api/expense-categories/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

test('expense category code cannot be changed on update', function () {
    putJson("/api/expense-categories/{$this->category->ulid}", ['code' => 'LAIN-KODE', 'name' => 'Nama Baru'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');

    expect($this->category->refresh()->code)->not->toBe('LAIN-KODE');
});

// --- CRUD dana kas kecil ---------------------------------------------------

test('petty cash fund store derives company from branch and starts at zero balance', function () {
    $response = postJson('/api/petty-cash-funds', [
        'code' => 'KK-CAB-02',
        'name' => 'Kas Kecil Cabang Dua',
        'branch_id' => $this->branch->id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '3000000.00',
    ])->assertCreated();

    expect($response->json('data.current_balance'))->toBe('0.00');
    expect(PettyCashFund::query()->where('code', 'KK-CAB-02')->value('company_id'))
        ->toBe($this->branch->company_id);
});

test('petty cash fund update ignores balance and rejects branch change', function () {
    // Saldo tidak pernah bisa diubah lewat API: field itu diabaikan oleh validator update.
    putJson("/api/petty-cash-funds/{$this->fund->ulid}", [
        'name' => 'Kas Kecil Pusat Revisi',
        'current_balance' => '999999.00',
    ])->assertOk();

    $this->fund->refresh();
    expect($this->fund->name)->toBe('Kas Kecil Pusat Revisi');
    expect((string) $this->fund->current_balance)->toBe('0.00');

    // Pindah cabang ditolak (prohibited pada update).
    putJson("/api/petty-cash-funds/{$this->fund->ulid}", [
        'branch_id' => Branch::factory()->create()->id,
    ])->assertStatus(422)->assertJsonValidationErrors('branch_id');

    expect($this->fund->refresh()->branch_id)->toBe($this->branch->id);
});

test('replenishment summary computes shortfall with bcmath', function () {
    $this->fund->update(['current_balance' => '1250000.50']);

    getJson("/api/petty-cash-funds/{$this->fund->ulid}/replenishment-summary")
        ->assertOk()
        ->assertJsonPath('data.replenish_amount', '3749999.50')
        ->assertJsonPath('data.needs_replenishment', true);
});

// --- Transaksi: opening, disbursement, replenishment, return ---------------

test('opening transaction posts balanced journal and raises fund balance', function () {
    $ulid = draftTransaction();

    postTransaction($ulid)->assertOk()->assertJsonPath('data.status', 'posted');

    $this->fund->refresh();
    expect((string) $this->fund->current_balance)->toBe('2000000.00');

    $entry = JournalEntry::query()->findOrFail(PettyCashTransaction::query()->where('ulid', $ulid)->value('journal_entry_id'));
    $debit = $entry->lines->sum('debit');
    $credit = $entry->lines->sum('credit');
    expect(bccomp((string) $debit, (string) $credit, 2))->toBe(0);
    expect($entry->lines->where('account_id', $this->cashAccount->id)->first()->department_id)->toBeNull();
});

test('disbursement posts expense to category account and reduces balance', function () {
    $this->fund->update(['current_balance' => '2000000.00']);

    $ulid = draftTransaction([
        'type' => 'disbursement',
        'amount' => '150000.00',
        'expense_category_id' => $this->category->id,
        'counterpart_account_id' => null,
    ]);

    postTransaction($ulid, ['receipt_upload_id' => receiptToken()])->assertOk();

    expect((string) $this->fund->refresh()->current_balance)->toBe('1850000.00');
});

test('department only tags expense line of disbursement and never the cash line', function () {
    $this->fund->update(['current_balance' => '500000.00']);
    $department = Department::factory()->create();

    $ulid = draftTransaction([
        'type' => 'disbursement',
        'amount' => '75000.00',
        'expense_category_id' => $this->category->id,
        'counterpart_account_id' => null,
        'department_id' => $department->id,
    ]);

    postTransaction($ulid, ['receipt_upload_id' => receiptToken()])->assertOk();

    $entry = JournalEntry::query()->findOrFail(
        PettyCashTransaction::query()->where('ulid', $ulid)->value('journal_entry_id'),
    );

    $expenseLine = $entry->lines->firstWhere('account_id', $this->expenseAccount->id);
    $cashLine = $entry->lines->firstWhere('account_id', $this->cashAccount->id);

    expect($expenseLine->department_id)->toBe($department->id);
    expect($cashLine->department_id)->toBeNull();
    expect(bccomp((string) $entry->lines->sum('debit'), (string) $entry->lines->sum('credit'), 2))->toBe(0);
});

test('replenishment restores fund up to imprest limit', function () {
    $ulid = draftTransaction([
        'type' => 'replenishment',
        'amount' => '3000000.00',
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    postTransaction($ulid)->assertOk();

    expect((string) $this->fund->refresh()->current_balance)->toBe('3000000.00');
});

test('return posts cash back to counterpart account and reduces fund balance', function () {
    $this->fund->update(['current_balance' => '1000000.00']);

    $ulid = draftTransaction([
        'type' => 'return',
        'amount' => '400000.00',
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    postTransaction($ulid)->assertOk();

    expect((string) $this->fund->refresh()->current_balance)->toBe('600000.00');
});

test('return that would drive balance negative is rejected with 422', function () {
    $this->fund->update(['current_balance' => '100000.00']);

    $ulid = draftTransaction([
        'type' => 'return',
        'amount' => '250000.00',
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    postTransaction($ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.insufficient_balance');

    expect((string) $this->fund->refresh()->current_balance)->toBe('100000.00');
});

test('return post then cancel restores the exact starting balance', function () {
    $this->fund->update(['current_balance' => '1000000.00']);

    $ulid = draftTransaction([
        'type' => 'return',
        'amount' => '400000.00',
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    postTransaction($ulid)->assertOk();
    expect((string) $this->fund->refresh()->current_balance)->toBe('600000.00');

    $approver = createTestUserWithPermissions(['petty_cash', 'petty_cash.cancel']);
    bindUserToBranch($approver, $this->branch);
    Sanctum::actingAs($approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/cancel")->assertOk();

    expect((string) $this->fund->refresh()->current_balance)->toBe('1000000.00');
});

// --- Guard saldo, imprest, dan kwitansi ------------------------------------

test('disbursement that would drive balance negative is rejected with 422', function () {
    $this->fund->update(['current_balance' => '100000.00']);

    $ulid = draftTransaction([
        'type' => 'disbursement',
        'amount' => '250000.00',
        'expense_category_id' => $this->category->id,
        'counterpart_account_id' => null,
    ]);

    postTransaction($ulid, ['receipt_upload_id' => receiptToken()])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.insufficient_balance');

    expect((string) $this->fund->refresh()->current_balance)->toBe('100000.00');
});

test('opening that exceeds imprest limit is rejected with 422', function () {
    $ulid = draftTransaction(['amount' => '5000001.00']);

    postTransaction($ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.exceeds_imprest_limit');
});

test('disbursement above category receipt rule without receipt is rejected with 422', function () {
    $this->fund->update(['current_balance' => '500000.00']);

    $ulid = draftTransaction([
        'type' => 'disbursement',
        'amount' => '50000.00',
        'expense_category_id' => $this->category->id,
        'counterpart_account_id' => null,
    ]);

    postTransaction($ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.receipt_required');
});

test('receipt upload token from another purpose is rejected with 422', function () {
    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $this->fund->id,
        'type' => 'disbursement',
        'transaction_date' => '2026-03-02',
        'amount' => '50000.00',
        'description' => 'Fotokopi dokumen tender',
        'expense_category_id' => $this->category->id,
        'receipt_upload_id' => receiptToken('test', test()->user),
    ])->assertStatus(422)->assertJsonValidationErrors('receipt_upload_id');
});

test('chunked receipt is promoted into permanent folder and token is marked used', function () {
    $this->fund->update(['current_balance' => '500000.00']);
    $token = receiptToken();

    $ulid = draftTransaction([
        'type' => 'disbursement',
        'amount' => '50000.00',
        'expense_category_id' => $this->category->id,
        'counterpart_account_id' => null,
    ]);

    postTransaction($ulid, ['receipt_upload_id' => $token])->assertOk();

    $transaction = PettyCashTransaction::query()->where('ulid', $ulid)->firstOrFail();
    expect($transaction->receipt_path)->toStartWith('treasury/petty-cash-vouchers/');
    expect(ChunkedUpload::query()->whereKey($token)->value('status'))->toBe(ChunkedUpload::STATUS_USED);
});

// --- Segregation of duties ------------------------------------------------

test('user cannot post a transaction they created themselves', function () {
    $ulid = draftTransaction();

    // Pembuat (bukan approver) mencoba memposting sendiri.
    Sanctum::actingAs($this->user, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'treasury.self_approval_forbidden');

    expect((string) $this->fund->refresh()->current_balance)->toBe('0.00');
});

test('a different user can post a transaction created by someone else', function () {
    $ulid = draftTransaction();

    $approver = createTestUserWithPermissions(['petty_cash', 'petty_cash.post']);
    bindUserToBranch($approver, $this->branch);
    Sanctum::actingAs($approver, ['*']);

    postTransaction($ulid)->assertOk()->assertJsonPath('data.status', 'posted');
});

// --- Pembatalan & jurnal balik ---------------------------------------------

test('cancelling a posted opening creates reversal journal and rolls balance back', function () {
    $ulid = draftTransaction();
    postTransaction($ulid)->assertOk();

    $approver = createTestUserWithPermissions(['petty_cash', 'petty_cash.cancel']);
    bindUserToBranch($approver, $this->branch);
    Sanctum::actingAs($approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect((string) $this->fund->refresh()->current_balance)->toBe('0.00');

    $transaction = PettyCashTransaction::query()->where('ulid', $ulid)->firstOrFail();
    expect($transaction->reversal_journal_entry_id)->not->toBeNull();
});

test('cancelling an opening that would make balance negative is rejected with 422', function () {
    $ulid = draftTransaction();
    postTransaction($ulid)->assertOk();

    // Saldo dikurangi di luar transaksi agar pembatalan melewati batas nol.
    $this->fund->update(['current_balance' => '100.00']);

    postJson("/api/petty-cash-transactions/{$ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.cancel_negative_balance');
});

test('posting into a closed period is rejected and leaves balance untouched', function () {
    $ulid = draftTransaction(['transaction_date' => '2026-03-02']);

    DB::table('period_closings')->insert([
        'ulid' => PublicUlidColumn::generate(),
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
        'status' => 'closed',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    postTransaction($ulid)->assertStatus(422);

    expect((string) $this->fund->refresh()->current_balance)->toBe('0.00');
});

// --- Isolasi cabang --------------------------------------------------------

test('transactions of another branch are invisible and return 404', function () {
    $otherBranch = Branch::factory()->create();
    $otherFund = PettyCashFund::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'gl_account_id' => $this->cashAccount->id,
    ]);
    $otherTransaction = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $otherFund->id,
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
    ]);

    getJson("/api/petty-cash-transactions/{$otherTransaction->ulid}")->assertNotFound();
});

// --- Idempotensi seeder & COA ---------------------------------------------

test('treasury coa accounts and settings are idempotent across reseeding', function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CoaSeeder::class);

    expect(Account::query()->where('coa_version_id', $this->coa->id)->where('code', '11350')->count())->toBe(1);
    expect(Account::query()->where('coa_version_id', $this->coa->id)->where('code', '21250')->count())->toBe(1);

    expect(Setting::query()->where('key', 'treasury_employee_advance_account_id')->value('value'))
        ->not->toBeNull();
    expect(Setting::query()->where('key', 'treasury_expense_payable_account_id')->value('value'))
        ->not->toBeNull();
});

test('expense category and petty cash seeders are idempotent and free of demo markers', function () {
    $this->seed(ExpenseCategorySeeder::class);
    $this->seed(ExpenseCategorySeeder::class);
    $this->seed(PettyCashSeeder::class);
    $this->seed(PettyCashSeeder::class);

    $codes = ExpenseCategory::query()->pluck('code');
    expect($codes->unique()->count())->toBe($codes->count());

    $visible = ExpenseCategory::query()->pluck('name')
        ->merge(PettyCashFund::query()->pluck('name'))
        ->merge(ExpenseCategory::query()->pluck('code'))
        ->merge(PettyCashFund::query()->pluck('code'));

    foreach ($visible as $value) {
        expect(strtolower((string) $value))->not->toContain('sample')
            ->not->toContain('dummy')
            ->not->toContain('contoh')
            ->not->toContain('lorem');
    }
});
