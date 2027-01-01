<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

// Pembatalan memposting jurnal pembalik bertanggal now(); patok ke 2026 agar tetap di COA 2026 fixtur.
beforeEach(fn () => Carbon::setTestNow('2026-03-15 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

/**
 * Hardening B4–B8 (#1042 review). Mandiri: setiap test membangun COA, cabang, dana, dan
 * pengguna sendiri, tanpa bergantung pada test lain.
 */
beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->seed(CoaSeeder::class);

    $this->coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    FiscalYear::query()->firstOrCreate(
        ['name' => '2026'],
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open'],
    );

    $this->branch = Branch::factory()->create();
    $this->cashAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '11120')->firstOrFail();
    $this->bankAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '11110')->firstOrFail();
    $this->expenseAccount = Account::query()->where('coa_version_id', $this->coa->id)->where('code', '52000')->firstOrFail();

    $this->user = hardeningUser(['petty_cash', 'petty_cash.create', 'petty_cash.edit', 'petty_cash.delete', 'petty_cash.post', 'petty_cash.cancel', 'expense_category', 'expense_category.create']);
    $this->approver = hardeningUser(['petty_cash', 'petty_cash.post', 'petty_cash.cancel']);
    Sanctum::actingAs($this->user, ['*']);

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
 * Pengguna dengan izin tertentu yang terikat ke cabang uji lewat Employment aktif.
 *
 * @param  list<string>  $permissions
 */
function hardeningUser(array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => test()->branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * Token chunk upload completed milik $owner untuk purpose tertentu.
 */
function hardeningReceipt(User $owner, string $purpose = 'petty_cash_voucher'): string
{
    $upload = ChunkedUpload::factory()->completed('application/pdf')->create([
        'user_id' => $owner->id,
        'purpose' => $purpose,
        'original_name' => 'kwitansi-bbm.pdf',
    ]);

    Storage::disk('local')->put($upload->stored_path, '%PDF-1.4 kwitansi');

    return (string) $upload->id;
}

/**
 * Draft disbursement berkategori wajib kwitansi, dibuat sebagai $creator.
 */
function hardeningDraft(User $creator, array $overrides = []): string
{
    Sanctum::actingAs($creator, ['*']);

    $response = postJson('/api/petty-cash-transactions', array_merge([
        'petty_cash_fund_id' => test()->fund->id,
        'type' => 'disbursement',
        'transaction_date' => '2026-03-02',
        'amount' => '50000.00',
        'description' => 'Bensin kendaraan operasional',
        'expense_category_id' => test()->category->id,
    ], $overrides))->assertCreated();

    return (string) $response->json('data.ulid');
}

// --- B4: lampiran bukti oleh pembuat draft & approver ----------------------

test('receipt uploaded by draft creator is stored on the draft and survives posting by approver', function () {
    test()->fund->update(['current_balance' => '500000.00']);

    $token = hardeningReceipt($this->user);
    $ulid = hardeningDraft($this->user, ['receipt_upload_id' => $token]);

    $draft = PettyCashTransaction::query()->where('ulid', $ulid)->firstOrFail();
    expect($draft->receipt_path)->toStartWith('treasury/petty-cash-vouchers/');

    Sanctum::actingAs($this->approver, ['*']);
    postJson("/api/petty-cash-transactions/{$ulid}/post")->assertOk();

    expect(PettyCashTransaction::query()->where('ulid', $ulid)->value('receipt_path'))->toStartWith('treasury/petty-cash-vouchers/');
});

test('approver can attach receipt on /post when posting a draft', function () {
    test()->fund->update(['current_balance' => '500000.00']);

    $ulid = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post", [
        'receipt_upload_id' => hardeningReceipt($this->approver),
    ])->assertOk();

    expect(PettyCashTransaction::query()->where('ulid', $ulid)->value('receipt_path'))->toStartWith('treasury/petty-cash-vouchers/');
});

test('post rejects a receipt token owned by another user with 422', function () {
    test()->fund->update(['current_balance' => '500000.00']);

    $ulid = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post", [
        'receipt_upload_id' => hardeningReceipt($this->user),
    ])->assertStatus(422)->assertJsonValidationErrors('receipt_upload_id');
});

test('post rejects a receipt token with the wrong purpose with 422', function () {
    $ulid = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post", [
        'receipt_upload_id' => hardeningReceipt($this->approver, 'test'),
    ])->assertStatus(422)->assertJsonValidationErrors('receipt_upload_id');
});

test('post rejects an expired receipt token with 422', function () {
    $ulid = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);

    $token = hardeningReceipt($this->approver);
    ChunkedUpload::query()->whereKey($token)->update(['expires_at' => now()->subDay()]);

    postJson("/api/petty-cash-transactions/{$ulid}/post", ['receipt_upload_id' => $token])
        ->assertStatus(422)
        ->assertJsonValidationErrors('receipt_upload_id');
});

test('post rejects an already used receipt token with 422', function () {
    test()->fund->update(['current_balance' => '500000.00']);

    $token = hardeningReceipt($this->approver);
    $first = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);
    postJson("/api/petty-cash-transactions/{$first}/post", ['receipt_upload_id' => $token])->assertOk();

    $second = hardeningDraft($this->user);
    postJson("/api/petty-cash-transactions/{$second}/post", ['receipt_upload_id' => $token])
        ->assertStatus(422)
        ->assertJsonValidationErrors('receipt_upload_id');
});

test('post rejects a non-scalar receipt_upload_id with 422', function () {
    $ulid = hardeningDraft($this->user);
    Sanctum::actingAs($this->approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post", [
        'receipt_upload_id' => ['not', 'scalar'],
    ])->assertStatus(422)->assertJsonValidationErrors('receipt_upload_id');
});

// --- B5: update memvalidasi cabang & draft sebelum validasi --------------

test('update of a draft in another branch returns 404 before validation', function () {
    $ulid = hardeningDraft($this->user);
    $otherBranch = Branch::factory()->create();
    PettyCashTransaction::query()->where('ulid', $ulid)->update(['branch_id' => $otherBranch->id]);

    putJson("/api/petty-cash-transactions/{$ulid}", ['amount' => 'abc'])
        ->assertNotFound();
});

test('update rejects changing the petty cash fund with 422', function () {
    $ulid = hardeningDraft($this->user);

    putJson("/api/petty-cash-transactions/{$ulid}", ['petty_cash_fund_id' => $this->fund->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('petty_cash_fund_id');
});

test('store with a fund of another branch returns 404 and does not leak fund existence', function () {
    $otherBranch = Branch::factory()->create();
    $otherFund = PettyCashFund::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'gl_account_id' => $this->cashAccount->id,
    ]);

    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $otherFund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '1000.00',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => $this->bankAccount->id,
    ])->assertNotFound();
});

// --- B6: angka, tanggal, akun postable, dan fund aktif --------------------

test('amount in scientific notation is rejected with 422', function () {
    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $this->fund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '1e5',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => $this->bankAccount->id,
    ])->assertStatus(422)->assertJsonValidationErrors('amount');
});

test('amount overflowing DECIMAL(15,2) is rejected with 422', function () {
    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $this->fund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '12345678901234.00',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => $this->bankAccount->id,
    ])->assertStatus(422)->assertJsonValidationErrors('amount');
});

test('expense category max_amount_per_claim rejects scientific notation with 422', function () {
    postJson('/api/expense-categories', [
        'code' => 'TOL-SCI',
        'name' => 'Tol Notasi Ilmiah',
        'default_account_id' => $this->expenseAccount->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => '1e5',
    ])->assertStatus(422)->assertJsonValidationErrors('max_amount_per_claim');
});

test('transaction_date must use Y-m-d format', function () {
    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $this->fund->id,
        'type' => 'opening',
        'transaction_date' => '02/03/2026',
        'amount' => '1000.00',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => $this->bankAccount->id,
    ])->assertStatus(422)->assertJsonValidationErrors('transaction_date');
});

test('counterpart account equal to fund GL account is rejected with 422', function () {
    postJson('/api/petty-cash-transactions', [
        'petty_cash_fund_id' => $this->fund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '1000.00',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => $this->cashAccount->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'treasury.counterpart_equals_fund_account');
});

test('posting is rejected when fund became inactive after draft creation', function () {
    $ulid = hardeningDraft($this->user, [
        'type' => 'opening',
        'amount' => '1000.00',
        'expense_category_id' => null,
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    $this->fund->update(['is_active' => false]);
    Sanctum::actingAs($this->approver, ['*']);

    postJson("/api/petty-cash-transactions/{$ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.fund_inactive');
});

// --- B7: hapus dana yang punya transaksi --------------------------------

test('deleting a fund that has transactions returns 422 instead of 500', function () {
    PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
    ]);

    deleteJson("/api/petty-cash-funds/{$this->fund->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.fund_has_transactions');

    expect(PettyCashFund::query()->whereKey($this->fund->id)->exists())->toBeTrue();
});

// --- B8: kode dana unik per cabang --------------------------------------

test('same fund code is allowed in a different branch and rejected within the same branch', function () {
    $otherBranch = Branch::factory()->create();

    PettyCashFund::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'code' => 'KK-SAMA-01',
        'gl_account_id' => $this->cashAccount->id,
    ]);

    // Kode sama di cabang lain tidak boleh bentrok, tetapi di cabang sendiri harus ditolak.
    postJson('/api/petty-cash-funds', [
        'code' => 'KK-SAMA-01',
        'name' => 'Kas Kecil Cabang Utama',
        'branch_id' => $this->branch->id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '3000000.00',
    ])->assertCreated();

    postJson('/api/petty-cash-funds', [
        'code' => 'KK-SAMA-01',
        'name' => 'Kas Kecil Duplikat',
        'branch_id' => $this->branch->id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '3000000.00',
    ])->assertStatus(422)->assertJsonValidationErrors('code');
});

// --- Polish aman ---------------------------------------------------------

test('imprest limit below current balance is rejected with 422', function () {
    $this->fund->update(['current_balance' => '2000000.00']);

    putJson("/api/petty-cash-funds/{$this->fund->ulid}", ['imprest_limit' => '1000000.00'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'treasury.imprest_below_balance');
});

test('fund currency is stored uppercase on update', function () {
    putJson("/api/petty-cash-funds/{$this->fund->ulid}", ['currency' => 'usd'])->assertOk();

    expect($this->fund->refresh()->currency)->toBe('USD');
});

test('cancelling a posted transaction keeps the original approver', function () {
    $ulid = hardeningDraft($this->user, [
        'type' => 'opening',
        'amount' => '1000.00',
        'expense_category_id' => null,
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    Sanctum::actingAs($this->approver, ['*']);
    postJson("/api/petty-cash-transactions/{$ulid}/post")->assertOk();
    $approvedBy = PettyCashTransaction::query()->where('ulid', $ulid)->value('approved_by');

    $canceller = hardeningUser(['petty_cash', 'petty_cash.cancel']);
    Sanctum::actingAs($canceller, ['*']);
    postJson("/api/petty-cash-transactions/{$ulid}/cancel")->assertOk();

    expect(PettyCashTransaction::query()->where('ulid', $ulid)->value('approved_by'))->toBe($approvedBy);
});
