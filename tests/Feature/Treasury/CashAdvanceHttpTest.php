<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExchangeRate;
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
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

/*
 * Cakupan HTTP CashAdvanceController (T3B-PR2, #1049): index, show, store, update (partial PUT),
 * destroy, submit, disburse, return-excess, cancel. Setiap test membangun datanya sendiri.
 */

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    Setting::set('treasury_employee_advance_account_id', (string) cashAdvanceHttpAccount($coa, '11350')->id);
    Setting::set('treasury_expense_payable_account_id', (string) cashAdvanceHttpAccount($coa, '21250')->id);
    Setting::set('fx_realized_gain_account_id', (string) cashAdvanceHttpAccount($coa, '71100')->id);
    Setting::set('fx_realized_loss_account_id', (string) cashAdvanceHttpAccount($coa, '81100')->id);
});

function cashAdvanceHttpAccount(CoaVersion $coa, string $code): Account
{
    return Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();
}

function cashAdvanceHttpBindBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
}

/**
 * Pengguna dengan izin cash_advance penuh, terikat ke satu cabang (pembatasan cabang aktif).
 */
function cashAdvanceHttpActor(Branch $branch, array $permissions = []): User
{
    $user = createTestUserWithPermissions($permissions !== [] ? $permissions : [
        'cash_advance',
        'cash_advance.create',
        'cash_advance.edit',
        'cash_advance.delete',
        'cash_advance.disburse',
        'cash_advance.settle',
        'cash_advance.cancel',
    ]);
    cashAdvanceHttpBindBranch($user, $branch);

    return $user;
}

function cashAdvanceHttpCashAccountId(): int
{
    return (int) cashAdvanceHttpAccount(CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail(), '11110')->id;
}

test('index mengembalikan uang muka dalam cabang pengguna saja (cakupan cabang)', function () {
    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $actor = cashAdvanceHttpActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $own = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id]);
    $foreign = CashAdvanceFactory::new()->create(['branch_id' => $otherBranch->id, 'company_id' => $otherBranch->company_id]);

    $response = getJson('/api/cash-advances');

    $response->assertOk();
    // Cakupan cabang: dokumen milik cabang sendiri ada, dokumen cabang lain tidak ikut tampil.
    $ulids = collect($response->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($own->ulid)
        ->and($ulids)->not->toContain($foreign->ulid);
});

test('index memfilter status dan menerima per_page di luar rentang (dibatasi 1..100)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_DRAFT]);
    CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_CANCELLED]);

    $filtered = getJson('/api/cash-advances?status=cancelled&per_page=500');

    $filtered->assertOk();
    expect(collect($filtered->json('data'))->pluck('status')->unique()->all())->toBe([CashAdvance::STATUS_CANCELLED]);
});

test('index mendukung pencarian nomor dan tujuan, mengabaikan wildcard LIKE, dan array tidak 500', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $match = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'purpose' => 'Perjalanan dinas Surabaya']);
    $other = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'purpose' => 'Pembelian perlengkapan']);

    $byPurpose = getJson('/api/cash-advances?search=Surabaya&per_page=15');
    $byPurpose->assertOk();
    $ulids = collect($byPurpose->json('data'))->pluck('ulid')->all();
    expect($ulids)->toContain($match->ulid)->and($ulids)->not->toContain($other->ulid);

    $byNumber = getJson('/api/cash-advances?search=' . urlencode($other->advance_number));
    expect(collect($byNumber->json('data'))->pluck('ulid')->all())->toBe([$other->ulid]);

    expect(getJson('/api/cash-advances?search=%25')->json('data'))->toBe([]);
    getJson('/api/cash-advances?search[]=x')->assertOk();
});

test('index menerima beberapa status dipisah koma dan memfilter employee_id; nilai non-skalar diabaikan', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $disbursed = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_DISBURSED]);
    $partial = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_PARTIALLY_SETTLED]);
    $draft = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_DRAFT]);

    $settlable = collect(getJson('/api/cash-advances?status=disbursed,partially_settled')->json('data'))->pluck('ulid')->all();
    expect($settlable)->toContain($disbursed->ulid)->toContain($partial->ulid)->not->toContain($draft->ulid);

    $byEmployee = collect(getJson('/api/cash-advances?employee_id=' . $draft->employee_id)->json('data'))->pluck('ulid')->all();
    expect($byEmployee)->toContain($draft->ulid);

    getJson('/api/cash-advances?status[]=draft&employee_id[]=1')->assertOk();
});

test('show mengembalikan dokumen dalam cabang dan 404 untuk cabang lain', function () {
    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $own = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id]);
    $foreign = CashAdvanceFactory::new()->create(['branch_id' => $otherBranch->id, 'company_id' => $otherBranch->company_id]);

    getJson('/api/cash-advances/' . $own->ulid)->assertOk()->assertJsonPath('data.ulid', $own->ulid);
    getJson('/api/cash-advances/' . $foreign->ulid)->assertNotFound();
});

test('show dengan id numerik lewat fallback ULID tetap dibatasi cabang (bukan kebocoran lintas cabang)', function () {
    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $foreign = CashAdvanceFactory::new()->create(['branch_id' => $otherBranch->id, 'company_id' => $otherBranch->company_id]);

    // Fallback numerik (config ulid.numeric_route_fallback) hanya mencari kunci; cakupan cabang tetap berlaku.
    getJson('/api/cash-advances/' . $foreign->id)->assertNotFound();
});

test('store membuat uang muka draft dengan kurs R1 dan base amount dari resolver', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $response = postJson('/api/cash-advances', [
        'employee_id' => $employee->id,
        'request_date' => '2026-12-07',
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'purpose' => 'Perjalanan dinas',
    ]);

    $response->assertCreated();
    expect($response->json('data.status'))->toBe(CashAdvance::STATUS_DRAFT)
        ->and($response->json('data.base_amount'))->toBe('1500000.00');
});

test('store dengan IDR dan kurs != 1 ditolak 422 (resolver komersial)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $response = postJson('/api/cash-advances', [
        'employee_id' => $employee->id,
        'request_date' => '2026-12-07',
        'currency' => 'IDR',
        'exchange_rate' => '2.000000',
        'amount' => '100000',
        'purpose' => 'Perjalanan dinas',
    ]);

    $response->assertUnprocessable();
});

test('store menolak mata uang yang tidak terdaftar (exists:currencies,code)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $response = postJson('/api/cash-advances', [
        'employee_id' => $employee->id,
        'request_date' => '2026-12-07',
        'currency' => 'ZZZ',
        'amount' => '100000',
        'purpose' => 'Perjalanan dinas',
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors(['currency']);
});

test('store dengan karyawan tanpa penempatan aktif dijawab 404 oleh cakupan cabang (sebelum validasi)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);
    $orphan = CashAdvanceFactory::employeeWithBranch(null);
    Employment::query()->where('employee_id', $orphan->id)->delete();

    $response = postJson('/api/cash-advances', [
        'employee_id' => $orphan->id,
        'request_date' => '2026-12-07',
        'amount' => '100000',
        'purpose' => 'Perjalanan dinas',
    ]);

    // Karyawan tanpa cabang berada di luar cakupan pengguna: 404 sebelum validasi (anti-oracle).
    // Fail-closed 422 treasury.employee_branch_missing tetap ada di CreateCashAdvanceAction untuk jalur tanpa cakupan cabang.
    $response->assertNotFound();
});

test('update partial PUT hanya mengubah field yang dikirim dan menghitung ulang base', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'purpose' => 'Lama',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['amount' => '200.00']);

    $response->assertOk();
    expect($response->json('data.amount'))->toBe('200.00')
        ->and($response->json('data.base_amount'))->toBe('3000000.00')
        ->and($response->json('data.purpose'))->toBe('Lama');
});

test('update dengan currency null eksplisit diabaikan dan tidak menulis NULL ke kolom NOT NULL', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['currency' => null, 'amount' => '150.00']);

    $response->assertOk();
    expect($response->json('data.currency'))->toBe('USD')
        ->and($response->json('data.base_amount'))->toBe('2250000.00');
});

test('update mengubah mata uang ke IDR dengan kurs != 1 ditolak 422', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['currency' => 'IDR', 'exchange_rate' => '15000.000000']);

    $response->assertUnprocessable();
});

test('update draft USD ke IDR dengan kurs null eksplisit memakai kurs 1 dan base = nominal', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['currency' => 'IDR', 'exchange_rate' => null, 'amount' => '250000.00']);

    $response->assertOk();
    expect($response->json('data.currency'))->toBe('IDR')
        ->and($response->json('data.exchange_rate'))->toBe('1.000000')
        ->and($response->json('data.base_amount'))->toBe('250000.00');
});

test('update draft USD ke IDR tanpa menyertakan kurs (mata uang berubah) juga memakai kurs 1', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['currency' => 'IDR']);

    $response->assertOk();
    expect($response->json('data.exchange_rate'))->toBe('1.000000')
        ->and($response->json('data.base_amount'))->toBe('100.00');
});

test('update draft IDR ke USD dengan kurs kosong meresolusi kurs PSAK 10 efektif (bukan kurs 1 lama)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    ExchangeRate::factory()->create([
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '15800.000000',
        'effective_from' => '2020-01-01',
        'effective_to' => null,
        'branch_id' => null,
        'company_id' => $branch->company_id,
    ]);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000000.00',
        'base_amount' => '1000000.00',
        'request_date' => '2026-12-01',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['currency' => 'USD', 'exchange_rate' => null, 'amount' => '100.00']);

    $response->assertOk();
    expect($response->json('data.currency'))->toBe('USD')
        ->and($response->json('data.exchange_rate'))->toBe('15800.000000')
        ->and($response->json('data.base_amount'))->toBe('1580000.00');
});

test('update menolak needed_date sebelum request_date tersimpan pada partial PUT', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'request_date' => '2026-12-10',
        'needed_date' => '2026-12-12',
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['needed_date' => '2026-12-01']);

    $response->assertUnprocessable()->assertJsonValidationErrors(['needed_date']);
});

test('update dengan dokumen non-draft ditolak 422 not_draft', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    putJson('/api/cash-advances/' . $advance->ulid, ['purpose' => 'Ubah'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_draft');
});

test('update dokumen cabang lain dijawab 404 sebelum validasi', function () {
    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $foreign = CashAdvanceFactory::new()->create([
        'branch_id' => $otherBranch->id,
        'company_id' => $otherBranch->company_id,
    ]);

    putJson('/api/cash-advances/' . $foreign->ulid, ['amount' => 'bukan-angka'])->assertNotFound();
});

test('destroy menghapus draft dan menolak non-draft dengan 422', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $draft = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_DRAFT]);
    $approved = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_APPROVED]);

    deleteJson('/api/cash-advances/' . $approved->ulid)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_draft');

    deleteJson('/api/cash-advances/' . $draft->ulid)->assertNoContent();
    expect(CashAdvance::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('submit tanpa alur persetujuan aktif ditolak 422 approval_flow_missing', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => CashAdvance::STATUS_DRAFT]);

    postJson('/api/cash-advances/' . $advance->ulid . '/submit')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.approval_flow_missing');
});

test('disburse dengan akun kas tidak valid ditolak 422 oleh PostableAccountRule', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/disburse', ['payment_account_id' => 999999999])
        ->assertUnprocessable();
});

test('disburse menerima kas valid, membukukan jurnal seimbang, dan status disbursed', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    $response = postJson('/api/cash-advances/' . $advance->ulid . '/disburse', [
        'payment_account_id' => cashAdvanceHttpCashAccountId(),
    ]);

    $response->assertOk()->assertJsonPath('data.status', CashAdvance::STATUS_DISBURSED);
    $journal = JournalEntry::query()->findOrFail($response->json('data.disbursement_journal_entry_id'));
    expect($journal->lines->sum('debit'))->toEqual($journal->lines->sum('credit'));
});

test('disburse dokumen yang belum disetujui ditolak 422 not_approved', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DRAFT,
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/disburse', [
        'payment_account_id' => cashAdvanceHttpCashAccountId(),
    ])->assertUnprocessable()->assertJsonPath('error_code', 'treasury.cash_advance_not_approved');
});

test('return-excess menolak IDR dengan kurs != 1 (422) dan menerima kurs IDR 1', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000000.00',
        'base_amount' => '1000000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => cashAdvanceHttpCashAccountId(),
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/return-excess', [
        'amount' => '100000.00',
        'exchange_rate' => '2.000000',
        'entry_date' => now()->toDateString(),
    ])->assertUnprocessable();

    postJson('/api/cash-advances/' . $advance->ulid . '/return-excess', [
        'amount' => '100000.00',
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ])->assertOk();
});

test('return-excess melebihi sisa ditolak 422 return_exceeds_remaining', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000.00',
        'base_amount' => '1000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => cashAdvanceHttpCashAccountId(),
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/return-excess', [
        'amount' => '5000.00',
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ])->assertUnprocessable()->assertJsonPath('error_code', 'treasury.return_exceeds_remaining');
});

test('cancel uang muka draft menjadi cancelled tanpa jurnal', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_DRAFT,
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/cancel')
        ->assertOk()
        ->assertJsonPath('data.status', CashAdvance::STATUS_CANCELLED);
});

test('cancel uang muka yang sudah cancelled ditolak 422 not_cancellable', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => CashAdvance::STATUS_CANCELLED,
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/cancel')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'treasury.not_cancellable');
});

test('pengguna tanpa izin cash_advance ditolak 403 oleh gerbang izin', function () {
    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions([]);
    cashAdvanceHttpBindBranch($user, $branch);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/cash-advances')->assertForbidden();
});

test('update partial PUT hanya needed_date valid tanpa request_date berhasil (B5)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'request_date' => '2026-12-10',
        'needed_date' => null,
    ]);

    $response = putJson('/api/cash-advances/' . $advance->ulid, ['needed_date' => '2026-12-15']);

    $response->assertOk()->assertJsonPath('data.needed_date', '2026-12-15');
    expect($advance->refresh()->needed_date?->toDateString())->toBe('2026-12-15');
});

test('update partial PUT needed_date null eksplisit mengosongkan nilai lama (B5)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'request_date' => '2026-12-10',
        'needed_date' => '2026-12-12',
    ]);

    putJson('/api/cash-advances/' . $advance->ulid, ['needed_date' => null])->assertOk();

    expect($advance->refresh()->needed_date)->toBeNull();
});

test('store memakai company_id penempatan walau cabang tanpa perusahaan (tidak pernah 0, B7)', function () {
    $branch = Branch::factory()->create();
    $actor = cashAdvanceHttpActor($branch);
    Sanctum::actingAs($actor, ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $companyId = $branch->company_id;
    $branch->update(['company_id' => null]);

    $response = postJson('/api/cash-advances', [
        'employee_id' => $employee->id,
        'request_date' => now()->toDateString(),
        'amount' => '500000.00',
        'currency' => 'IDR',
        'purpose' => 'Perjalanan dinas Surabaya',
    ]);

    $response->assertCreated();
    $created = CashAdvance::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    expect($created->company_id)->toBe($companyId);

    putJson('/api/cash-advances/' . $created->ulid, ['amount' => '750000.00'])->assertOk();
});

test('update dan return-excess pada uang muka tanpa company_id meneruskan null murni (B7)', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cashAdvanceHttpActor($branch), ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => null,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000000.00',
        'base_amount' => '1000000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => cashAdvanceHttpCashAccountId(),
    ]);

    postJson('/api/cash-advances/' . $advance->ulid . '/return-excess', [
        'amount' => '100000.00',
        'exchange_rate' => '1.000000',
        'entry_date' => now()->toDateString(),
    ])->assertOk();

    $draft = CashAdvanceFactory::new()->create([
        'branch_id' => $branch->id,
        'company_id' => null,
        'amount' => '200000.00',
        'base_amount' => '200000.00',
    ]);

    putJson('/api/cash-advances/' . $draft->ulid, ['amount' => '300000.00'])->assertOk();
    expect($draft->refresh()->company_id)->toBeNull();
});
