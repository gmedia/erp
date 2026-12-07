<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

/**
 * Cakupan tes B1 (PostableAccountRule di rulesFor), B2 (fund & kategori), B3 (branch_id 422),
 * serta jalur index/show/destroy. Mandiri: setiap test membangun datanya sendiri.
 */
beforeEach(function () {
    $this->seed(CoaSeeder::class);

    $this->coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    FiscalYear::query()->firstOrCreate(
        ['name' => '2026'],
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open'],
    );

    $this->branch = Branch::factory()->create();
    $this->cashAccount = coverageAccount($this->coa->id, '11120');
    $this->bankAccount = coverageAccount($this->coa->id, '11110');
    $this->expenseAccount = coverageAccount($this->coa->id, '52000');
    // Akun induk (punya anak) sehingga tidak postable.
    $this->headerAccount = coverageAccount($this->coa->id, '11000');

    $this->user = coverageUser(['petty_cash', 'petty_cash.create', 'petty_cash.edit', 'petty_cash.delete', 'expense_category', 'expense_category.create', 'expense_category.edit', 'expense_category.delete']);
    Sanctum::actingAs($this->user, ['*']);

    $this->fund = PettyCashFund::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '5000000.00',
        'current_balance' => '0.00',
    ]);
});

/**
 * Akun COA aktif berdasarkan kode di COA aktif.
 */
function coverageAccount(int $coaVersionId, string $code): Account
{
    return Account::query()->where('coa_version_id', $coaVersionId)->where('code', $code)->firstOrFail();
}

/**
 * Pengguna dengan izin tertentu yang terikat ke cabang uji lewat Employment aktif.
 *
 * @param  list<string>  $permissions
 */
function coverageUser(array $permissions, ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => ($branch ?? test()->branch)->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * Payload transaksi opening valid untuk fund uji.
 *
 * @return array<string, mixed>
 */
function coverageOpeningPayload(array $overrides = []): array
{
    return array_merge([
        'petty_cash_fund_id' => test()->fund->id,
        'type' => 'opening',
        'transaction_date' => '2026-03-02',
        'amount' => '1000.00',
        'description' => 'Pengisian awal kas',
        'counterpart_account_id' => test()->bankAccount->id,
    ], $overrides);
}

// --- B1: counterpart_account_id wajib postable pada POST & PUT -------------

test('store transaction rejects a non-existent counterpart account with 422', function () {
    postJson('/api/petty-cash-transactions', coverageOpeningPayload(['counterpart_account_id' => 999999999]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

test('store transaction rejects a header counterpart account with 422', function () {
    postJson('/api/petty-cash-transactions', coverageOpeningPayload(['counterpart_account_id' => $this->headerAccount->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

test('store transaction rejects an inactive counterpart account with 422', function () {
    $this->bankAccount->update(['is_active' => false]);

    postJson('/api/petty-cash-transactions', coverageOpeningPayload())
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

test('store transaction rejects a counterpart account from an archived COA with 422', function () {
    $archived = CoaVersion::factory()->create(['status' => 'archived']);
    $archivedAccount = Account::factory()->create([
        'coa_version_id' => $archived->id,
        'code' => '99990',
        'is_active' => true,
    ]);

    postJson('/api/petty-cash-transactions', coverageOpeningPayload(['counterpart_account_id' => $archivedAccount->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

test('update transaction rejects a non-postable counterpart account with 422 instead of 500', function () {
    $draft = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->user->id,
        'type' => 'opening',
        'status' => PettyCashTransaction::STATUS_DRAFT,
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    putJson("/api/petty-cash-transactions/{$draft->ulid}", ['counterpart_account_id' => $this->headerAccount->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

test('update transaction rejects a missing counterpart account with 422 instead of 500', function () {
    $draft = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->user->id,
        'type' => 'opening',
        'status' => PettyCashTransaction::STATUS_DRAFT,
        'counterpart_account_id' => $this->bankAccount->id,
    ]);

    putJson("/api/petty-cash-transactions/{$draft->ulid}", ['counterpart_account_id' => 999999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors('counterpart_account_id');
});

// --- B2: gl_account_id fund & default_account_id kategori pada store & update --

test('store fund rejects a non-postable GL account with 422', function () {
    postJson('/api/petty-cash-funds', [
        'code' => 'KK-HDR-01',
        'name' => 'Kas Kecil Induk',
        'branch_id' => $this->branch->id,
        'gl_account_id' => $this->headerAccount->id,
        'imprest_limit' => '3000000.00',
    ])->assertStatus(422)->assertJsonValidationErrors('gl_account_id');
});

test('update fund rejects a non-postable GL account with 422', function () {
    putJson("/api/petty-cash-funds/{$this->fund->ulid}", ['gl_account_id' => $this->headerAccount->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('gl_account_id');
});

test('store expense category rejects a non-postable default account with 422', function () {
    postJson('/api/expense-categories', [
        'code' => 'BBM-HDR',
        'name' => 'Bahan Bakar Induk',
        'default_account_id' => $this->headerAccount->id,
    ])->assertStatus(422)->assertJsonValidationErrors('default_account_id');
});

test('update expense category rejects a non-postable default account with 422', function () {
    $category = ExpenseCategory::factory()->create(['default_account_id' => $this->expenseAccount->id]);

    putJson("/api/expense-categories/{$category->ulid}", ['default_account_id' => $this->headerAccount->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('default_account_id');
});

// --- B3: branch_id hilang untuk user cabang -> 422, bukan 403 ---------------

test('store fund without branch_id returns 422 for a branch-scoped user, not 403', function () {
    $branchUser = coverageUser(['petty_cash', 'petty_cash.create'], $this->branch);
    Sanctum::actingAs($branchUser, ['*']);

    postJson('/api/petty-cash-funds', [
        'code' => 'KK-NOBR-01',
        'name' => 'Kas Kecil Tanpa Cabang',
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '3000000.00',
    ])->assertStatus(422)->assertJsonValidationErrors('branch_id');
});

// --- Happy path index / show / destroy -------------------------------------

test('fund index filters by branch and returns only that branch funds', function () {
    $otherBranch = Branch::factory()->create();
    PettyCashFund::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'gl_account_id' => $this->cashAccount->id,
    ]);

    $response = getJson('/api/petty-cash-funds?branch_id=' . $this->branch->id)->assertOk();

    $ulids = collect($response->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($this->fund->ulid);
    expect($ulids)->toHaveCount(1);
});

test('fund show returns the fund by ulid', function () {
    getJson("/api/petty-cash-funds/{$this->fund->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $this->fund->ulid);
});

test('fund destroy without transactions succeeds', function () {
    $empty = PettyCashFund::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'gl_account_id' => $this->cashAccount->id,
    ]);

    deleteJson("/api/petty-cash-funds/{$empty->ulid}")->assertNoContent();

    expect(PettyCashFund::query()->whereKey($empty->id)->exists())->toBeFalse();
});

test('transaction index filters by branch and status and returns matching rows only', function () {
    $draft = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->user->id,
        'status' => PettyCashTransaction::STATUS_DRAFT,
    ]);

    $otherBranch = Branch::factory()->create();
    $otherFund = PettyCashFund::factory()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'gl_account_id' => $this->cashAccount->id,
    ]);
    PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $otherFund->id,
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
        'created_by' => $this->user->id,
        'status' => PettyCashTransaction::STATUS_DRAFT,
    ]);

    $response = getJson('/api/petty-cash-transactions?status=' . PettyCashTransaction::STATUS_DRAFT . '&branch_id=' . $this->branch->id)->assertOk();

    expect(collect($response->json('data'))->pluck('ulid')->all())->toBe([$draft->ulid]);
});

test('transaction store with array-shaped identifiers returns 422 instead of 500', function (string $field, mixed $value) {
    postJson('/api/petty-cash-transactions', coverageOpeningPayload([$field => $value]))
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'counterpart_account_id nested array' => ['counterpart_account_id', [['1']]],
    'counterpart_account_id array' => ['counterpart_account_id', ['1']],
    'department_id array' => ['department_id', ['1']],
    'expense_category_id array' => ['expense_category_id', [['1']]],
]);

test('fund store with array-shaped identifiers returns 422 instead of 500', function (string $field, mixed $value) {
    $payload = array_merge([
        'code' => 'KK-ARR-01',
        'name' => 'Kas Kecil Array',
        'branch_id' => $this->branch->id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '3000000.00',
    ], [$field => $value]);

    postJson('/api/petty-cash-funds', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'code array' => ['code', ['X']],
    'branch_id nested array' => ['branch_id', [['1']]],
    'gl_account_id nested array' => ['gl_account_id', [['1']]],
]);

test('transaction show returns the transaction by ulid', function () {
    $draft = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->user->id,
    ]);

    getJson("/api/petty-cash-transactions/{$draft->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $draft->ulid);
});

test('transaction destroy removes a draft transaction', function () {
    $draft = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->user->id,
        'status' => PettyCashTransaction::STATUS_DRAFT,
    ]);

    deleteJson("/api/petty-cash-transactions/{$draft->ulid}")->assertNoContent();

    expect(PettyCashTransaction::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('expense category index, show, and destroy work for an unused category', function () {
    $category = ExpenseCategory::factory()->create(['default_account_id' => $this->expenseAccount->id]);

    getJson('/api/expense-categories')->assertOk();
    getJson("/api/expense-categories/{$category->ulid}")->assertOk()->assertJsonPath('data.ulid', $category->ulid);
    deleteJson("/api/expense-categories/{$category->ulid}")->assertNoContent();

    expect(ExpenseCategory::query()->whereKey($category->id)->exists())->toBeFalse();
});
