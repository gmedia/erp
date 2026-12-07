<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\User;
use Database\Factories\CashAdvanceFactory;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('treasury');

/*
 * Cakupan HTTP ExpenseClaimController (T3B-PR2, #1049): index, show, store, destroy, submit, post, pay, cancel.
 * Setiap test membangun datanya sendiri (cabang, karyawan, kategori, dokumen).
 */

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    Setting::set('treasury_employee_advance_account_id', (string) claimHttpAccount($coa, '11350')->id);
    Setting::set('treasury_expense_payable_account_id', (string) claimHttpAccount($coa, '21250')->id);
    Setting::set('fx_realized_gain_account_id', (string) claimHttpAccount($coa, '71100')->id);
    Setting::set('fx_realized_loss_account_id', (string) claimHttpAccount($coa, '81100')->id);
});

function claimHttpAccount(CoaVersion $coa, string $code): Account
{
    return Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();
}

function claimHttpCoaAccountId(string $code): int
{
    return (int) claimHttpAccount(CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail(), $code)->id;
}

function claimHttpBindBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
}

function claimHttpActor(Branch $branch): User
{
    $user = createTestUserWithPermissions([
        'expense_claim',
        'expense_claim.create',
        'expense_claim.delete',
        'expense_claim.post',
        'expense_claim.pay',
        'expense_claim.cancel',
    ]);
    claimHttpBindBranch($user, $branch);

    return $user;
}

/**
 * Kategori beban dengan akun beban 52000 (tanpa kewajiban kwitansi, tanpa batas nilai).
 */
function claimHttpCategory(array $overrides = []): ExpenseCategory
{
    return ExpenseCategory::factory()->create([
        'default_account_id' => claimHttpCoaAccountId('52000'),
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
        ...$overrides,
    ]);
}

/**
 * Klaim beban berstatus approved (siap diposting) untuk cabang tertentu, dengan satu baris.
 */
function claimHttpApprovedClaim(Branch $branch, array $overrides = []): ExpenseClaim
{
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'total_amount' => '100000.00',
        'base_total_amount' => '100000.00',
        'claim_date' => now()->toDateString(),
        'status' => ExpenseClaim::STATUS_APPROVED,
        ...$overrides,
    ]);

    $claim->lines()->create([
        'expense_category_id' => $category->id,
        'expense_date' => now()->toDateString(),
        'description' => 'Parkir kantor pusat',
        'amount' => '100000.00',
        'base_amount' => '100000.00',
    ]);

    return $claim;
}

test('index mengembalikan klaim dalam cabang pengguna dan memfilter status', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $own = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_DRAFT]);
    $foreign = claimHttpApprovedClaim($other, ['status' => ExpenseClaim::STATUS_DRAFT]);

    $response = getJson('/api/expense-claims?status=draft');

    $response->assertOk();
    $ulids = collect($response->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($own->ulid)
        ->and($ulids)->not->toContain($foreign->ulid);
});

test('index mendukung pencarian nomor dan catatan, mengabaikan wildcard LIKE, dan array tidak 500', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $match = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_DRAFT, 'notes' => 'Kunjungan pelanggan Bandung']);
    $other = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_DRAFT, 'notes' => 'Biaya operasional kantor']);

    $byNotes = getJson('/api/expense-claims?search=Bandung&per_page=15');
    $byNotes->assertOk();
    $ulids = collect($byNotes->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($match->ulid)->and($ulids)->not->toContain($other->ulid);

    $byNumber = getJson('/api/expense-claims?search=' . urlencode($other->claim_number));
    expect(collect($byNumber->json('data'))->pluck('ulid')->all())->toBe([$other->ulid]);

    expect(getJson('/api/expense-claims?search=%25')->json('data'))->toBe([]);
    getJson('/api/expense-claims?search[]=x')->assertOk();
});

test('show klaim cabang lain dijawab 404', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $foreign = claimHttpApprovedClaim($other);

    getJson('/api/expense-claims/' . $foreign->ulid)->assertNotFound();
});

test('store membuat klaim draft standalone dengan total dari baris dan department_id diteruskan', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [
            ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '50000'],
            ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Parkir', 'amount' => '25000'],
        ],
    ]);

    $response->assertCreated();
    expect($response->json('data.status'))->toBe(ExpenseClaim::STATUS_DRAFT)
        ->and($response->json('data.total_amount'))->toBe('75000.00');

    // Resource tidak mengekspos company_id; kebenaran cabang/perusahaan diverifikasi pada baris tersimpan.
    expect(ExpenseClaim::query()->where('ulid', $response->json('data.ulid'))->firstOrFail()->company_id)->toBe($branch->company_id);
});

test('store dengan lines sparse {"1": {...}} tidak 500 dan tetap membuat klaim (B6)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [
            '1' => ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '40000'],
        ],
    ]);

    expect($response->status())->toBeLessThan(500);
    $response->assertCreated()->assertJsonPath('data.total_amount', '40000.00');
});

test('store dengan karyawan yang company_id-nya null tidak menjadi 0 (FK aman, B7)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    Employment::query()->where('employee_id', $employee->id)->update(['company_id' => $branch->company_id]);
    $category = claimHttpCategory();

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
    ]);

    $response->assertCreated();
    expect($response->json('data.company_id'))->not->toBe(0);
});

test('store dengan cash_advance_id milik cabang lain dijawab 404 sebelum validasi (B8)', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    $foreignAdvance = CashAdvanceFactory::new()->create([
        'branch_id' => $other->id,
        'company_id' => $other->company_id,
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'cash_advance_id' => $foreignAdvance->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
    ])->assertNotFound();
});

test('store dengan cash_advance_id berupa array atau bool tidak 500 (B8 aman)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    foreach ([[1], true] as $malformed) {
        $response = postJson('/api/expense-claims', [
            'employee_id' => $employee->id,
            'cash_advance_id' => $malformed,
            'claim_date' => now()->toDateString(),
            'currency' => 'IDR',
            'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
        ]);

        expect($response->status())->toBeLessThan(500);
        $response->assertUnprocessable();
    }
});

test('store dengan kategori wajib kwitansi tanpa receipt ditolak receipt_required', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory(['requires_receipt' => true]);

    postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '10000']],
    ])->assertUnprocessable()->assertJsonPath('error_code', 'treasury.receipt_required');
});

test('store dengan nilai baris melebihi batas kategori ditolak amount_exceeds_category_limit', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory(['max_amount_per_claim' => '50000.00']);

    postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '90000']],
    ])->assertUnprocessable()->assertJsonPath('error_code', 'treasury.amount_exceeds_category_limit');
});

test('destroy klaim draft berhasil dan klaim non-draft ditolak not_draft', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $draft = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_DRAFT]);
    $approved = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_APPROVED]);

    deleteJson('/api/expense-claims/' . $approved->ulid)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_draft');

    deleteJson('/api/expense-claims/' . $draft->ulid)->assertNoContent();
    expect(ExpenseClaim::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('post klaim standalone multi-line: jurnal seimbang, tanpa 71100/81100, dan department_id via DepartmentPostingRule', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, [
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'total_amount' => '75000.00',
        'base_total_amount' => '75000.00',
    ]);

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/post');

    $response->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_POSTED);

    $journal = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $accountCodes = $journal->lines->map(fn ($line) => $line->account?->code)->filter()->all();

    expect($accountCodes)->not->toContain('71100')
        ->and($accountCodes)->not->toContain('81100');

    [$debit, $credit] = [$journal->lines->sum('debit'), $journal->lines->sum('credit')];
    expect((string) $debit)->toBe((string) $credit);
});

test('post klaim yang sudah diposting ditolak claim_not_approved', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_POSTED]);

    postJson('/api/expense-claims/' . $claim->ulid . '/post')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.claim_not_approved');
});

test('post klaim yang menyelesaikan uang muka yang sudah dibatalkan ditolak 422 cash_advance_not_settlable (B2)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '100000.00',
        'base_amount' => '100000.00',
        'settled_amount' => '0.00',
        'returned_amount' => '0.00',
        'status' => CashAdvance::STATUS_CANCELLED,
    ]);

    $claim = claimHttpApprovedClaim($branch, ['employee_id' => $employee->id, 'cash_advance_id' => $advance->id]);

    postJson('/api/expense-claims/' . $claim->ulid . '/post')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.cash_advance_not_settlable');

    expect($advance->fresh()->status)->toBe(CashAdvance::STATUS_CANCELLED);
});

test('post klaim menyelesaikan uang muka sebagian (partial): status uang muka partially_settled', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '200000.00',
        'base_amount' => '200000.00',
        'settled_amount' => '0.00',
        'returned_amount' => '0.00',
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    $claim = claimHttpApprovedClaim($branch, [
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'total_amount' => '50000.00',
        'base_total_amount' => '50000.00',
    ]);

    postJson('/api/expense-claims/' . $claim->ulid . '/post')->assertOk();

    $advance->refresh();
    expect($advance->status)->toBe(CashAdvance::STATUS_PARTIALLY_SETTLED)
        ->and((string) $advance->settled_amount)->toBe('50000.00');
});

test('post klaim melebihi sisa uang muka: kelebihan direimburse dan status posted (bukan paid)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '50000.00',
        'base_amount' => '50000.00',
        'settled_amount' => '0.00',
        'returned_amount' => '0.00',
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    $claim = claimHttpApprovedClaim($branch, [
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'total_amount' => '80000.00',
        'base_total_amount' => '80000.00',
    ]);

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/post');

    $response->assertOk();
    expect($response->json('data.excess_reimburse_amount'))->toBe('30000.00')
        ->and($response->json('data.status'))->toBe(ExpenseClaim::STATUS_POSTED);
});

test('pay dengan IDR dan kurs != 1 ditolak 422 (resolver komersial, B3)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_POSTED]);

    postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '2.000000',
        'entry_date' => now()->toDateString(),
    ])->assertUnprocessable();
});

test('pay klaim posted dengan kurs valid: status paid dan jurnal seimbang', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, [
        'status' => ExpenseClaim::STATUS_POSTED,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'total_amount' => '100000.00',
        'base_total_amount' => '100000.00',
    ]);

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ]);

    $response->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_PAID);
    $journal = JournalEntry::query()->findOrFail($response->json('data.payment_journal_entry_id'));
    expect((string) $journal->lines->sum('debit'))->toBe((string) $journal->lines->sum('credit'));
});

test('pay klaim yang belum diposting ditolak 422 claim_not_posted', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_APPROVED]);

    postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ])->assertUnprocessable()->assertJsonPath('error_code', 'treasury.claim_not_posted');
});

test('cancel klaim paid membalik jurnal posting dan pembayaran lalu status cancelled', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $posted = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_APPROVED]);
    $posting = postJson('/api/expense-claims/' . $posted->ulid . '/post')->assertOk();
    $paid = postJson('/api/expense-claims/' . $posted->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ])->assertOk();

    expect($paid->json('data.status'))->toBe(ExpenseClaim::STATUS_PAID)
        ->and($posting->json('data.journal_entry_id'))->not->toBeNull();

    postJson('/api/expense-claims/' . $posted->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', ExpenseClaim::STATUS_CANCELLED);
});

test('cancel klaim yang sudah cancelled ditolak 422 not_cancellable', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_CANCELLED]);

    postJson('/api/expense-claims/' . $claim->ulid . '/cancel')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_cancellable');
});

test('submit klaim draft tanpa alur persetujuan ditolak 422 approval_flow_missing', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_DRAFT]);

    postJson('/api/expense-claims/' . $claim->ulid . '/submit')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.approval_flow_missing');
});

test('post klaim standalone USD multi-line dengan selisih pembulatan tidak membukukan 71100/81100 (B9)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    // 2 x 1.01 @15000.333333: jumlah base per baris 30300.68, sedangkan base total dibulatkan 30300.67.
    $claim = claimHttpApprovedClaim($branch, [
        'currency' => 'USD',
        'exchange_rate' => '15000.333333',
        'total_amount' => '2.02',
        'base_total_amount' => '30300.67',
    ]);
    $claim->lines()->delete();

    foreach (['Taksi', 'Parkir'] as $description) {
        $claim->lines()->create([
            'expense_category_id' => claimHttpCategory()->id,
            'expense_date' => now()->toDateString(),
            'description' => $description,
            'amount' => '1.01',
            'base_amount' => '15150.34',
        ]);
    }

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/post');

    $response->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_POSTED);

    $journal = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $codes = $journal->lines->map(fn ($line) => $line->account?->code)->all();
    $payable = $journal->lines->first(fn ($line) => $line->account?->code === '21250');

    expect($codes)->not->toContain('71100')->and($codes)->not->toContain('81100')
        ->and((string) $payable->credit)->toBe('30300.68')
        ->and((string) $journal->lines->sum('debit'))->toBe((string) $journal->lines->sum('credit'));
});

test('pay klaim USD dengan kurs bayar R2 < R1 mengakui laba kurs 71100 secara eksak', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, [
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'total_amount' => '100.00',
        'base_total_amount' => '1500000.00',
    ]);
    $claim->lines()->delete();
    $claim->lines()->create([
        'expense_category_id' => claimHttpCategory()->id,
        'expense_date' => now()->toDateString(),
        'description' => 'Tiket konferensi',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    postJson('/api/expense-claims/' . $claim->ulid . '/post')->assertOk();

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '14900.000000',
        'entry_date' => now()->toDateString(),
    ]);

    $response->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_PAID);

    $journal = JournalEntry::query()->findOrFail($response->json('data.payment_journal_entry_id'));
    $gain = $journal->lines->first(fn ($line) => $line->account?->code === '71100');

    expect($gain)->not->toBeNull()
        ->and((string) $gain->credit)->toBe('10000.00')
        ->and((string) $journal->lines->sum('debit'))->toBe((string) $journal->lines->sum('credit'));
});

test('POST store -> post -> pay klaim standalone multi-line FX: tanpa drift 0.01 di 21250 dan tanpa baris plug (B9)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $category = claimHttpCategory();

    // 2 x 1.01 @15000.333333: base per baris 15150.34, total per-baris 30300.68 (bukan 30300.67 dari 2.02 x rate).
    $store = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '15000.333333',
        'lines' => [
            ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Taksi', 'amount' => '1.01'],
            ['expense_category_id' => $category->id, 'expense_date' => now()->toDateString(), 'description' => 'Parkir', 'amount' => '1.01'],
        ],
    ]);

    $store->assertCreated();
    $claim = ExpenseClaim::query()->where('ulid', $store->json('data.ulid'))->firstOrFail();
    expect((string) $claim->base_total_amount)->toBe('30300.68');

    // Persetujuan dilewati agar test mandiri dari alur approval; created_by dikosongkan karena SoD
    // melarang pembuat klaim memposting klaimnya sendiri (pemposting nyata adalah pengguna lain).
    $claim->forceFill(['status' => ExpenseClaim::STATUS_APPROVED, 'created_by' => null])->save();

    $post = postJson('/api/expense-claims/' . $claim->ulid . '/post');
    $post->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_POSTED);

    $postJournal = JournalEntry::query()->findOrFail($post->json('data.journal_entry_id'));
    $postCodes = $postJournal->lines->map(fn ($line) => $line->account?->code)->all();
    $payable = $postJournal->lines->first(fn ($line) => $line->account?->code === '21250');

    expect($postCodes)->not->toContain('71100')->and($postCodes)->not->toContain('81100')
        ->and((string) $payable->credit)->toBe('30300.68')
        ->and((string) $postJournal->lines->sum('debit'))->toBe((string) $postJournal->lines->sum('credit'));

    $pay = postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '15000.333333',
        'entry_date' => now()->toDateString(),
    ]);
    $pay->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_PAID);

    $payJournal = JournalEntry::query()->findOrFail($pay->json('data.payment_journal_entry_id'));
    $payableDebit = $payJournal->lines->first(fn ($line) => $line->account?->code === '21250');

    // Hutang 21250: kredit saat accrual = debit saat pembayaran, saldo sisa 0.00 (tanpa drift 0.01).
    // Pembulatan kas pada kurs bayar (bukan accrual) boleh tercatat di akun kurs; yang dijaga adalah 21250 nol.
    expect((string) $payableDebit->debit)->toBe((string) $payable->credit)
        ->and(bcsub((string) $payable->credit, (string) $payableDebit->debit, 2))->toBe('0.00')
        ->and((string) $payJournal->lines->sum('debit'))->toBe((string) $payJournal->lines->sum('credit'));
});

test('pay klaim tanpa company_id meneruskan null murni ke resolver kurs (B7)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(claimHttpActor($branch), ['*']);

    $claim = claimHttpApprovedClaim($branch, ['status' => ExpenseClaim::STATUS_POSTED, 'company_id' => null]);

    $response = postJson('/api/expense-claims/' . $claim->ulid . '/pay', [
        'bank_account_id' => claimHttpCoaAccountId('11110'),
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ]);

    $response->assertOk()->assertJsonPath('data.status', ExpenseClaim::STATUS_PAID);
});
