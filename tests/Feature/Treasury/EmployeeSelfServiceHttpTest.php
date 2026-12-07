<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\Setting;
use App\Models\User;
use Database\Factories\CashAdvanceFactory;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('treasury');

/*
 * Cakupan HTTP self-service karyawan (ESS, #1049): index/store/submit/cancel untuk uang muka & klaim.
 * Dokumen dibatasi ke karyawan yang login; lintas kepemilikan dijawab 404.
 */

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    Setting::set('treasury_employee_advance_account_id', (string) essAccount($coa, '11350')->id);
    Setting::set('treasury_expense_payable_account_id', (string) essAccount($coa, '21250')->id);
    Setting::set('fx_realized_gain_account_id', (string) essAccount($coa, '71100')->id);
    Setting::set('fx_realized_loss_account_id', (string) essAccount($coa, '81100')->id);
});

function essAccount(CoaVersion $coa, string $code): Account
{
    return Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();
}

function essBindBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
}

/**
 * Karyawan ESS: pengguna dengan izin ess, terikat ke cabang, dan memiliki profil karyawan.
 */
function essActor(Branch $branch): User
{
    $user = createTestUserWithPermissions(['ess', 'expense_claim.create', 'cash_advance.create']);
    essBindBranch($user, $branch);

    return $user;
}

function essCategory(): ExpenseCategory
{
    return ExpenseCategory::factory()->create([
        'default_account_id' => (int) essAccount(CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail(), '52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);
}

test('ESS index uang muka hanya menampilkan dokumen milik karyawan yang login', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $own = CashAdvanceFactory::new()->create([
        'employee_id' => $actor->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
    ]);
    $stranger = CashAdvanceFactory::employeeWithBranch($branch);
    $foreign = CashAdvanceFactory::new()->create([
        'employee_id' => $stranger->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
    ]);

    $response = getJson('/api/ess/cash-advances');

    $response->assertOk();
    $ulids = collect($response->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($own->ulid)
        ->and($ulids)->not->toContain($foreign->ulid);
});

test('ESS index klaim hanya menampilkan klaim milik karyawan yang login', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $stranger = CashAdvanceFactory::employeeWithBranch($branch);
    $foreignClaim = ExpenseClaim::factory()->create([
        'employee_id' => $stranger->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => ExpenseClaim::STATUS_DRAFT,
    ]);

    $response = getJson('/api/ess/expense-claims');

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('ulid')->all())->not->toContain($foreignClaim->ulid);
});

test('ESS pengguna tanpa profil karyawan ditolak 403 oleh gerbang izin (bukan 500)', function () {
    // CheckPermission mensyaratkan employee + permission; user tanpa profil gagal di gerbang (403) sebelum employeeOrFail.
    $orphan = User::factory()->create();
    Sanctum::actingAs($orphan, ['*']);

    getJson('/api/ess/cash-advances')->assertForbidden();
});

test('ESS store uang muka mengambil karyawan dari profil dan mengabaikan employee_id dari payload', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $other = CashAdvanceFactory::employeeWithBranch($branch);

    // employee_id di payload dilarang untuk ESS (rule: prohibited) -> 422, tidak pernah dipakai diam-diam.
    postJson('/api/ess/cash-advances', [
        'employee_id' => $other->id,
        'request_date' => '2026-12-07',
        'amount' => '100000',
        'purpose' => 'Perjalanan dinas',
    ])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);

    $response = postJson('/api/ess/cash-advances', [
        'request_date' => '2026-12-07',
        'amount' => '100000',
        'purpose' => 'Perjalanan dinas',
    ]);

    $response->assertCreated();
    expect(CashAdvance::query()->where('ulid', $response->json('data.ulid'))->firstOrFail()->employee_id)
        ->toBe($actor->employee->id);
});

test('ESS submit dokumen uang muka milik karyawan lain dijawab 404 (IDOR)', function () {
    $branch = Branch::factory()->create();
    $owner = essActor($branch);
    $other = essActor($branch);

    $foreign = CashAdvanceFactory::new()->create([
        'employee_id' => $other->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DRAFT,
    ]);

    Sanctum::actingAs($owner, ['*']);

    postJson('/api/ess/cash-advances/' . $foreign->ulid . '/submit')->assertNotFound();
});

test('ESS cancel uang muka draft berhasil', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $actor->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DRAFT,
    ]);

    postJson('/api/ess/cash-advances/' . $advance->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', CashAdvance::STATUS_CANCELLED);
});

test('ESS cancel uang muka yang sudah dicairkan (disbursed) ditolak 422 not_cancellable (B4)', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $actor->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    postJson('/api/ess/cash-advances/' . $advance->ulid . '/cancel')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_cancellable');

    expect($advance->fresh()->status)->toBe(CashAdvance::STATUS_DISBURSED);
});

test('ESS cancel klaim yang sudah diposting (posted) ditolak 422 not_cancellable (B4)', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $actor->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => ExpenseClaim::STATUS_POSTED,
    ]);

    postJson('/api/ess/expense-claims/' . $claim->ulid . '/cancel')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_cancellable');

    expect($claim->fresh()->status)->toBe(ExpenseClaim::STATUS_POSTED);
});

test('ESS cancel klaim rejected (pra-GL) diizinkan', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $actor->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => ExpenseClaim::STATUS_REJECTED,
    ]);

    postJson('/api/ess/expense-claims/' . $claim->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', ExpenseClaim::STATUS_CANCELLED);
});

test('ESS store klaim dengan lines sparse {"1": {...}} tidak 500 (B6)', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);
    $category = essCategory();

    $response = postJson('/api/ess/expense-claims', [
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [
            '1' => ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '30000'],
        ],
    ]);

    expect($response->status())->toBeLessThan(500);
    $response->assertCreated();
});

test('ESS store klaim dengan company cabang null tidak menjadi company_id 0 (FK aman, B7)', function () {
    // employments.company_id NOT NULL, jadi kasus nyata B7 adalah company pada cabang yang null.
    // companyIdOf mempertahankan null (bukan (int) null = 0), sehingga tidak ada FK 500.
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);
    $category = essCategory();
    // Employment tetap punya company (NOT NULL). Kolom company pada cabang dikosongkan untuk menguji fallback.
    Branch::query()->whereKey($branch->id)->update(['company_id' => null]);

    $response = postJson('/api/ess/expense-claims', [
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
    ]);

    expect($response->status())->toBeLessThan(500);
    expect(ExpenseClaim::query()->where('ulid', $response->json('data.ulid'))->value('company_id'))->not->toBe(0);
});

test('ESS store klaim dengan cash_advance_id milik karyawan lain dijawab 404 (B8)', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);
    $category = essCategory();

    $stranger = CashAdvanceFactory::employeeWithBranch($branch);
    $foreignAdvance = CashAdvanceFactory::new()->create([
        'employee_id' => $stranger->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    postJson('/api/ess/expense-claims', [
        'cash_advance_id' => $foreignAdvance->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
    ])->assertNotFound();
});

test('ESS store klaim dengan cash_advance_id berupa array atau bool ditolak 422 tanpa 500', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);
    $category = essCategory();

    foreach ([['x'], true] as $malformed) {
        $response = postJson('/api/ess/expense-claims', [
            'cash_advance_id' => $malformed,
            'claim_date' => now()->toDateString(),
            'currency' => 'IDR',
            'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
        ]);

        expect($response->status())->toBeLessThan(500);
        $response->assertUnprocessable();
    }
});

test('ESS store klaim tanpa employee_id dan dengan lines kosong ditolak 422', function () {
    $branch = Branch::factory()->create();
    $actor = essActor($branch);
    Sanctum::actingAs($actor, ['*']);

    postJson('/api/ess/expense-claims', [
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [],
    ])->assertUnprocessable()->assertJsonValidationErrors(['lines']);
});

/*
 * Regresi PR #1070: user ESS-only (hanya izin `ess`) harus melihat grup menu induk, memuat kategori beban,
 * dan dapat membuat klaim beban sendiri tanpa 403.
 */
function essOnlyActor(Branch $branch): User
{
    $user = createTestUserWithPermissions(['ess']);
    essBindBranch($user, $branch);

    return $user;
}

test('ESS-only melihat menu induk treasury_expense beserta child Uang Muka dan Klaim Beban', function () {
    $user = createTestUserWithPermissions(['ess']);
    $this->seed(MenuSeeder::class);
    Sanctum::actingAs($user, ['*']);

    $menus = collect(getJson('/api/me')->assertOk()->json('menus'));
    $parent = $menus->firstWhere('name', 'treasury_expense');

    expect($parent)->not->toBeNull()
        ->and(collect($parent['children'])->pluck('name')->all())->toContain('cash_advance', 'expense_claim')
        ->and(collect($parent['children'])->pluck('name')->all())->not->toContain('petty_cash', 'expense_category');
});

test('ESS-only dapat GET /api/expense-categories (200, bukan 403) tetapi tidak dapat mengubah kategori', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(essOnlyActor($branch), ['*']);
    $category = essCategory();

    $response = getJson('/api/expense-categories');

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('ulid')->all())->toContain($category->ulid);

    getJson('/api/expense-categories/' . $category->ulid)->assertForbidden();
    postJson('/api/expense-categories', ['name' => 'Baru'])->assertForbidden();
});

test('user tanpa izin terkait ditolak 403 pada GET /api/expense-categories', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['warehouse']), ['*']);

    getJson('/api/expense-categories')->assertForbidden();
});

test('ESS-only berhasil membuat klaim beban sendiri', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(essOnlyActor($branch), ['*']);
    $category = essCategory();

    $response = postJson('/api/ess/expense-claims', [
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [
            ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Parkir', 'amount' => '15000'],
        ],
    ]);

    $response->assertCreated();
});
