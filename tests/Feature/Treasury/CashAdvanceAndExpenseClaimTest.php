<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\CashAdvances\CancelCashAdvanceAction;
use App\Actions\CashAdvances\DisburseCashAdvanceAction;
use App\Actions\CashAdvances\ReturnExcessCashAdvanceAction;
use App\Actions\ExpenseClaims\CancelExpenseClaimAction;
use App\Actions\ExpenseClaims\PayExpenseClaimAction;
use App\Actions\ExpenseClaims\PostExpenseClaimAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimLine;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Setting;
use App\Models\User;
use Database\Factories\CashAdvanceFactory;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('treasury');

/**
 * Akun GL dari COA aktif berdasarkan kode, dengan setting treasury/FX terhubung.
 * Setiap test membangun datanya sendiri (mandiri, tidak bergantung urutan).
 */
beforeEach(function () {
    $this->seed(CoaSeeder::class);
    // exists:currencies,code (SaveCashAdvanceRequest/SaveExpenseClaimRequest) butuh master mata uang.
    $this->seed(CurrencySeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    Setting::set('treasury_employee_advance_account_id', (string) treasuryAccount($coa, '11350')->id);
    Setting::set('treasury_expense_payable_account_id', (string) treasuryAccount($coa, '21250')->id);
    Setting::set('fx_realized_gain_account_id', (string) treasuryAccount($coa, '71100')->id);
    Setting::set('fx_realized_loss_account_id', (string) treasuryAccount($coa, '81100')->id);
});

/**
 * Akun GL dari COA aktif berdasarkan kode.
 */
function treasuryAccount(CoaVersion $coa, string $code): Account
{
    return Account::query()
        ->where('coa_version_id', $coa->id)
        ->where('code', $code)
        ->firstOrFail();
}

/**
 * Akun GL pada COA "COA 2026 Enhanced" (dipakai test yang memerlukan kas/beban).
 */
function treasuryCoaAccount(string $code): Account
{
    return treasuryAccount(CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail(), $code);
}

/**
 * Mengikat user ke cabang lewat penempatan aktif, agar cakupan cabang membatasi akses.
 */
function sodBindUserToBranch(User $user, Branch $branch): void
{
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
}

/**
 * Jumlah debit dan kredit satu jurnal (string BCMath) harus sama. Mengembalikan [debit, kredit].
 *
 * @return array{0: string, 1: string}
 */
function journalTotals(int $journalEntryId): array
{
    $debit = '0.00';
    $credit = '0.00';

    JournalEntry::query()->findOrFail($journalEntryId)->lines->each(function ($line) use (&$debit, &$credit): void {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    });

    return [$debit, $credit];
}

test('cash advance membuat kurs R1 dan base amount BCMath dari dokumen', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    expect($advance->status)->toBe(CashAdvance::STATUS_DRAFT)
        ->and($advance->base_amount)->toBe('1500000.00')
        ->and($advance->ulid)->toHaveLength(26);
});

test('pencairan uang muka USD di R1 menghasilkan jurnal seimbang 11350 vs kas', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    $cash = treasuryCoaAccount('11110');

    $disbursed = app(DisburseCashAdvanceAction::class)->execute($advance, (int) $cash->id);

    expect($disbursed->status)->toBe(CashAdvance::STATUS_DISBURSED);

    [$debit, $credit] = journalTotals($disbursed->disbursement_journal_entry_id);
    expect($debit)->toBe('1500000.00')->and($credit)->toBe('1500000.00');
});

test('pengembalian sisa USD dengan kurs R2 naik mengakui laba kurs 71100 secara eksak', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    $returned = app(ReturnExcessCashAdvanceAction::class)->execute($advance, '100.00', '15500.000000', now()->toDateString());

    expect($returned->status)->toBe(CashAdvance::STATUS_SETTLED);

    [$debit, $credit] = journalTotals($returned->settlement_journal_entry_id);
    expect($debit)->toBe('1550000.00')->and($credit)->toBe('1550000.00');

    $gain = JournalEntry::query()->findOrFail($returned->settlement_journal_entry_id)
        ->lines->firstWhere('account_id', treasuryCoaAccount('71100')->id);

    expect((string) $gain->credit)->toBe('50000.00');
});

test('pengembalian sisa USD dengan kurs R2 turun mengakui rugi kurs 81100 secara eksak', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    $returned = app(ReturnExcessCashAdvanceAction::class)->execute($advance, '100.00', '14500.000000', now()->toDateString());

    // Kas diterima 1.450.000 (R2) + rugi kurs 50.000 (debit 81100) = kredit 11350 1.500.000 (R1).
    [$debit, $credit] = journalTotals($returned->settlement_journal_entry_id);
    expect($debit)->toBe('1500000.00')->and($credit)->toBe('1500000.00');

    $loss = JournalEntry::query()->findOrFail($returned->settlement_journal_entry_id)
        ->lines->firstWhere('account_id', treasuryCoaAccount('81100')->id);

    expect((string) $loss->debit)->toBe('50000.00');
});

test('klaim standalone USD diakui 15000 lalu dibayar 15400 menghasilkan rugi kurs 40000', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'total_amount' => '100.00',
        'base_total_amount' => '1500000.00',
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);

    ExpenseClaimLine::factory()->create([
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'amount' => '100.00',
        'base_amount' => '1500000.00',
    ]);

    $posted = app(PostExpenseClaimAction::class)->execute($claim);
    expect($posted->status)->toBe(ExpenseClaim::STATUS_POSTED);

    $paid = app(PayExpenseClaimAction::class)->execute(
        $posted,
        (int) treasuryCoaAccount('11110')->id,
        '15400.000000',
        now()->toDateString(),
    );

    expect($paid->status)->toBe(ExpenseClaim::STATUS_PAID);

    $loss = JournalEntry::query()->findOrFail($paid->payment_journal_entry_id)
        ->lines->firstWhere('account_id', treasuryCoaAccount('81100')->id);

    expect((string) $loss->debit)->toBe('40000.00');
});

test('klaim menyelesaikan uang muka kurs naik: settled_amount, status, dan laba kurs 71100 eksak', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'total_amount' => '100.00',
        'base_total_amount' => '1550000.00',
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);

    ExpenseClaimLine::factory()->create([
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'amount' => '100.00',
        'base_amount' => '1550000.00',
    ]);

    $posted = app(PostExpenseClaimAction::class)->execute($claim);

    expect($posted->status)->toBe(ExpenseClaim::STATUS_PAID)
        ->and((string) $posted->excess_reimburse_amount)->toBe('0.00');

    $advance->refresh();
    expect($advance->settled_amount)->toBe('100.00')
        ->and($advance->status)->toBe(CashAdvance::STATUS_SETTLED);

    [$debit, $credit] = journalTotals($posted->journal_entry_id);
    expect($debit)->toBe('1550000.00')->and($credit)->toBe('1550000.00');

    $gain = JournalEntry::query()->findOrFail($posted->journal_entry_id)
        ->lines->firstWhere('account_id', treasuryCoaAccount('71100')->id);

    expect((string) $gain->credit)->toBe('50000.00');
});

test('klaim melebihi sisa uang muka: kelebihan direimburse lalu dibayar, status paid', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000000.00',
        'base_amount' => '1000000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'total_amount' => '1200000.00',
        'base_total_amount' => '1200000.00',
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);

    ExpenseClaimLine::factory()->create([
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'amount' => '1200000.00',
        'base_amount' => '1200000.00',
    ]);

    $posted = app(PostExpenseClaimAction::class)->execute($claim);

    expect($posted->status)->toBe(ExpenseClaim::STATUS_POSTED)
        ->and((string) $posted->excess_reimburse_amount)->toBe('200000.00');

    $paid = app(PayExpenseClaimAction::class)->execute(
        $posted,
        (int) treasuryCoaAccount('11110')->id,
        '1.000000',
        now()->toDateString(),
    );

    expect($paid->status)->toBe(ExpenseClaim::STATUS_PAID);

    $advance->refresh();
    expect($advance->settled_amount)->toBe('1000000.00')
        ->and($advance->status)->toBe(CashAdvance::STATUS_SETTLED);
});

test('endpoint uang muka menolak input array bersarang dengan 422 tanpa 500', function () {
    $user = createTestUserWithPermissions(['cash_advance', 'cash_advance.create']);
    Sanctum::actingAs($user, ['*']);

    $employee = CashAdvanceFactory::employeeWithBranch();

    $response = postJson('/api/cash-advances', [
        'employee_id' => [$employee->id],
        'request_date' => ['2026-12-07'],
        'amount' => ['1000'],
        'purpose' => ['x'],
    ]);

    expect($response->status())->toBeLessThan(500)->toBe(422);
});

test('endpoint uang muka menolak notasi ilmiah dan cabang lain sebelum validasi', function () {
    $ownBranch = Branch::factory()->create();
    $user = createTestUserWithPermissions(['cash_advance', 'cash_advance.create']);
    sodBindUserToBranch($user, $ownBranch);
    Sanctum::actingAs($user, ['*']);

    $ownEmployee = CashAdvanceFactory::employeeWithBranch($ownBranch);
    $foreignEmployee = CashAdvanceFactory::employeeWithBranch(Branch::factory()->create());

    $scientific = postJson('/api/cash-advances', [
        'employee_id' => $ownEmployee->id,
        'request_date' => '2026-12-07',
        'amount' => '1e5',
        'purpose' => 'Perjalanan dinas',
    ]);

    expect($scientific->status())->toBe(422)
        ->and($scientific->json('errors'))->toHaveKey('amount');

    $crossBranch = postJson('/api/cash-advances', [
        'employee_id' => $foreignEmployee->id,
        'request_date' => '2026-12-07',
        'amount' => '1000000',
        'purpose' => 'Perjalanan dinas',
    ]);

    // Anti-oracle: cabang lain dijawab 404 sebelum validasi, sehingga tidak ada 422 yang membocorkan data.
    expect($crossBranch->status())->toBe(404);
});

test('ESS: dokumen uang muka milik karyawan lain dijawab 404 (IDOR)', function () {
    // createTestUserWithPermissions sudah membuat Employee terkait user ($user->employee).
    $owner = createTestUserWithPermissions(['ess']);
    $other = createTestUserWithPermissions(['ess']);

    $foreignBranch = Branch::factory()->create();
    sodBindUserToBranch($other, $foreignBranch);

    $foreignAdvance = CashAdvanceFactory::new()->create([
        'employee_id' => $other->employee->id,
        'branch_id' => $foreignBranch->id,
        'company_id' => $foreignBranch->company_id,
        'status' => CashAdvance::STATUS_DRAFT,
    ]);

    Sanctum::actingAs($owner, ['*']);

    $response = postJson('/api/ess/cash-advances/' . $foreignAdvance->ulid . '/submit');

    expect($response->status())->toBe(404);
});

test('ESS: user tanpa profil karyawan dan tanpa izin ess ditolak gerbang izin (403), bukan 500', function () {
    $orphan = User::factory()->create();
    Sanctum::actingAs($orphan, ['*']);

    $response = getJson('/api/ess/cash-advances');

    expect($response->status())->toBe(403);
});

test('kategori wajib kwitansi menolak baris tanpa receipt_upload_id dengan treasury.receipt_required', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $user = createTestUserWithPermissions(['expense_claim', 'expense_claim.create']);
    sodBindUserToBranch($user, $branch);
    Sanctum::actingAs($user, ['*']);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => true,
        'max_amount_per_claim' => null,
    ]);

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [[
            'expense_category_id' => $category->id,
            'expense_date' => now()->toDateString(),
            'description' => 'Parkir kantor pusat',
            'amount' => '25000',
        ]],
    ]);

    expect($response->status())->toBe(422)
        ->and($response->json('error_code'))->toBe('treasury.receipt_required');
});

test('kwitansi chunk expense_receipt dipromosikan ke folder permanen saat klaim dibuat', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $user = createTestUserWithPermissions(['expense_claim', 'expense_claim.create']);
    sodBindUserToBranch($user, $branch);
    Sanctum::actingAs($user, ['*']);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => true,
        'max_amount_per_claim' => null,
    ]);

    $upload = ChunkedUpload::factory()->completed('application/pdf')->create([
        'user_id' => $user->id,
        'purpose' => 'expense_receipt',
        'original_name' => 'kwitansi-parkir.pdf',
    ]);
    Storage::disk('local')->put($upload->stored_path, '%PDF-1.4 kwitansi');

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [[
            'expense_category_id' => $category->id,
            'expense_date' => now()->toDateString(),
            'description' => 'Parkir kantor pusat',
            'amount' => '25000',
            'receipt_upload_id' => $upload->id,
        ]],
    ]);

    expect($response->status())->toBe(201);

    $line = ExpenseClaimLine::query()->where('expense_claim_id', $response->json('data.id'))->firstOrFail();
    expect($line->receipt_path)->toStartWith('treasury/expense-receipts/')
        ->and($upload->fresh()->used_at)->not->toBeNull();
});

test('nilai baris melebihi max_amount_per_claim kategori ditolak 422', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $user = createTestUserWithPermissions(['expense_claim', 'expense_claim.create']);
    sodBindUserToBranch($user, $branch);
    Sanctum::actingAs($user, ['*']);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => '100000.00',
    ]);

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [[
            'expense_category_id' => $category->id,
            'expense_date' => now()->toDateString(),
            'description' => 'Makan siang tamu',
            'amount' => '250000',
        ]],
    ]);

    expect($response->status())->toBe(422)
        ->and($response->json('error_code'))->toBe('treasury.amount_exceeds_category_limit');
});

test('klaim dengan uang muka berbeda mata uang ditolak currency_mismatch', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);
    $user = createTestUserWithPermissions(['expense_claim', 'expense_claim.create']);
    sodBindUserToBranch($user, $branch);
    Sanctum::actingAs($user, ['*']);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'amount' => '100.00',
        'base_amount' => '1500000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
    ]);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);

    $response = postJson('/api/expense-claims', [
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'claim_date' => now()->toDateString(),
        'currency' => 'IDR',
        'lines' => [[
            'expense_category_id' => $category->id,
            'expense_date' => now()->toDateString(),
            'description' => 'Biaya hotel',
            'amount' => '100000',
        ]],
    ]);

    expect($response->status())->toBe(422)
        ->and($response->json('error_code'))->toBe('treasury.currency_mismatch');
});

test('pencairan uang muka ditolak saat periode bulan jurnal sudah ditutup (PeriodClosing)', function () {
    // Pakai tahun fiskal yang sudah ada untuk tanggal hari ini (dari CoaSeeder). Membuat tahun kedua
    // dengan rentang sama membuat lookup tahun fiskal menemukan baris yang tidak terkunci.
    $fiscalYear = FiscalYear::query()
        ->where('start_date', '<=', now()->toDateString())
        ->where('end_date', '>=', now()->toDateString())
        ->firstOrFail();

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'closing_type' => 'monthly',
        'period_year' => (int) now()->year,
        'period_month' => (int) now()->month,
    ]);

    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '500000.00',
        'base_amount' => '500000.00',
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    $journalsBefore = JournalEntry::query()->count();

    expect(fn () => app(DisburseCashAdvanceAction::class)->execute($advance, (int) treasuryCoaAccount('11110')->id))
        ->toThrow(ValidationException::class);

    expect(JournalEntry::query()->count())->toBe($journalsBefore)
        ->and($advance->fresh()->status)->toBe(CashAdvance::STATUS_APPROVED);
});

test('pembatalan uang muka yang sudah dicairkan membalik jurnal pencairan dan status menjadi cancelled', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '500000.00',
        'base_amount' => '500000.00',
        'status' => CashAdvance::STATUS_APPROVED,
    ]);

    $disbursed = app(DisburseCashAdvanceAction::class)->execute($advance, (int) treasuryCoaAccount('11110')->id);

    $cancelled = app(CancelCashAdvanceAction::class)->execute($disbursed);

    expect($cancelled->status)->toBe(CashAdvance::STATUS_CANCELLED)
        ->and($cancelled->reversal_journal_entry_id)->not->toBeNull();

    [$debit, $credit] = journalTotals($cancelled->reversal_journal_entry_id);
    expect($debit)->toBe('500000.00')->and($credit)->toBe('500000.00');
});

test('pembatalan klaim posted membalik jurnal dan mengembalikan settled_amount uang muka', function () {
    $branch = Branch::factory()->create();
    $employee = CashAdvanceFactory::employeeWithBranch($branch);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '1000000.00',
        'base_amount' => '1000000.00',
        'status' => CashAdvance::STATUS_DISBURSED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    $category = ExpenseCategory::factory()->create([
        'default_account_id' => treasuryCoaAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'cash_advance_id' => $advance->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'total_amount' => '400000.00',
        'base_total_amount' => '400000.00',
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);

    ExpenseClaimLine::factory()->create([
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'amount' => '400000.00',
        'base_amount' => '400000.00',
    ]);

    $posted = app(PostExpenseClaimAction::class)->execute($claim);
    expect($advance->fresh()->settled_amount)->toBe('400000.00');

    $cancelled = app(CancelExpenseClaimAction::class)->execute($posted);

    expect($cancelled->status)->toBe(ExpenseClaim::STATUS_CANCELLED)
        ->and($advance->fresh()->settled_amount)->toBe('0.00')
        ->and($advance->fresh()->status)->toBe(CashAdvance::STATUS_DISBURSED);
});

test('pembatalan uang muka yang sudah punya penyelesaian ditolak cash_advance_has_usage', function () {
    $advance = CashAdvanceFactory::new()->create([
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '500000.00',
        'base_amount' => '500000.00',
        'settled_amount' => '100000.00',
        'status' => CashAdvance::STATUS_PARTIALLY_SETTLED,
        'payment_account_id' => treasuryCoaAccount('11110')->id,
    ]);

    expect(fn () => app(CancelCashAdvanceAction::class)->execute($advance))
        ->toThrow(ApiErrorException::class);
});

test('persetujuan final uang muka lewat ApproveApprovalRequestAction memirror status approved dan approved_by', function () {
    $branch = Branch::factory()->create();
    $submitter = createTestUserWithPermissions(['cash_advance', 'cash_advance.create']);
    sodBindUserToBranch($submitter, $branch);
    $approver = createTestUserWithPermissions(['cash_advance', 'cash_advance.approve']);
    sodBindUserToBranch($approver, $branch);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $submitter->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount' => '750000.00',
        'base_amount' => '750000.00',
        'created_by' => $submitter->id,
        'status' => CashAdvance::STATUS_PENDING_APPROVAL,
    ]);

    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    $request = ApprovalRequest::factory()->create([
        'approvable_type' => CashAdvance::class,
        'approvable_id' => $advance->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
    ]);

    $step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    app(ApproveApprovalRequestAction::class)->execute($request, $step, $approver->id, null);

    $advance->refresh();
    expect($advance->status)->toBe(CashAdvance::STATUS_APPROVED)
        ->and($advance->approved_by)->toBe($approver->id);
});

test('SoD: pembuat uang muka tidak bisa menyetujui dokumennya sendiri (inbox dan approve)', function () {
    $branch = Branch::factory()->create();
    $creator = createTestUserWithPermissions(['cash_advance', 'cash_advance.create', 'cash_advance.approve']);
    sodBindUserToBranch($creator, $branch);

    $advance = CashAdvanceFactory::new()->create([
        'employee_id' => $creator->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'created_by' => $creator->id,
        'status' => CashAdvance::STATUS_PENDING_APPROVAL,
    ]);

    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $creator->id,
    ]);

    $request = ApprovalRequest::factory()->create([
        'approvable_type' => CashAdvance::class,
        'approvable_id' => $advance->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $creator->id,
    ]);

    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    $inbox = ApprovalRequestStep::query()->pendingInboxForUser($creator->id)->count();

    expect($inbox)->toBe(0)
        ->and($advance->forbidsSelfApprovalUserIds())->toContain($creator->id);
});

test('SoD: karyawan pemohon klaim tidak bisa memposting klaimnya sendiri (403 self_approval_forbidden)', function () {
    $branch = Branch::factory()->create();
    $employeeUser = createTestUserWithPermissions(['expense_claim', 'expense_claim.post']);
    sodBindUserToBranch($employeeUser, $branch);

    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employeeUser->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'created_by' => null,
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);

    // Pemohon yang login mencoba memposting klaimnya sendiri: SoD harus menolak (403).
    Sanctum::actingAs($employeeUser, ['*']);

    expect(fn () => app(PostExpenseClaimAction::class)->execute($claim))
        ->toThrow(ApiErrorException::class);
    expect($claim->fresh()->status)->toBe(ExpenseClaim::STATUS_APPROVED);
});
