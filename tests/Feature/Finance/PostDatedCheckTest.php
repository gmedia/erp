<?php

use App\Actions\SalesOrders\CheckCustomerCreditLimitAction;
use App\Actions\SalesOrders\ConfirmSalesOrderAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PostDatedCheck;
use App\Models\PostDatedCheckAllocation;
use App\Models\PostDatedCheckJournal;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\Finance\PostDatedCheck\PostDatedCheckService;
use App\Services\FinancialReportService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('post-dated-checks');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
    $this->seed(CoaSeeder::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{company: Company, branch: Branch, customer: Customer, supplier: Supplier, fiscalYear: FiscalYear, coa: CoaVersion, bank: Account, giroReceivable: Account, giroPayable: Account, ar: Account, ap: Account}
 */
function pdcWorld(?Company $company = null): array
{
    $company ??= Company::factory()->create([
        'name' => 'PT Giro Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Cabang Jakarta',
    ]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Giro',
    ]);
    $supplier = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pemasok Giro',
    ]);
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $account = static fn (string $code): Account => Account::query()
        ->where('coa_version_id', $coa->id)
        ->where('code', $code)
        ->firstOrFail();

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => $customer,
        'supplier' => $supplier,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'bank' => $account('11110'),
        'giroReceivable' => $account('11150'),
        'giroPayable' => $account('21170'),
        'ar' => $account('11200'),
        'ap' => $account('21100'),
    ];
}

/**
 * @param  list<string>  $extraPermissions
 */
function pdcUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make(
        $branch->id,
        ['post_dated_check'],
        ['post_dated_check.create', 'post_dated_check.edit', ...$extraPermissions],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pdcInvoice(Branch $branch, Customer $customer, array $overrides = []): CustomerInvoice
{
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    return CustomerInvoice::factory()->sent()->create(array_merge([
        'invoice_number' => 'INV-GM-' . strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => '2026-05-01',
        'due_date' => '2026-05-31',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 1000000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 1000000,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pdcBill(Branch $branch, Supplier $supplier, array $overrides = []): SupplierBill
{
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    return SupplierBill::factory()->confirmed()->create(array_merge([
        'bill_number' => 'BILL-GM-' . strtoupper(uniqid()),
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'bill_date' => '2026-05-01',
        'due_date' => '2026-05-31',
        'status' => 'confirmed',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 1000000,
        'amount_paid' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 1000000,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pdcPayload(Branch $branch, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branch->id,
        'check_number' => 'CHK-000123',
        'issuer_bank_name' => 'Bank Nusantara',
        'issue_date' => '2026-06-01',
        'maturity_date' => '2026-07-01',
        'amount' => '1000000.00',
    ], $overrides);
}

/**
 * @return array<string, array<string, mixed>>
 */
function pdcJournalLinesByCode(JournalEntry $journal): array
{
    $journal->loadMissing('lines.account');

    return $journal->lines
        ->keyBy(fn ($line): string => (string) $line->account->code)
        ->all();
}

test('CoaSeeder creates 11150 and 21170 as non-cash accounts with settings and is idempotent', function () {
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    $receivable = Account::query()->where('coa_version_id', $coa->id)->where('code', '11150')->firstOrFail();
    $payable = Account::query()->where('coa_version_id', $coa->id)->where('code', '21170')->firstOrFail();

    expect($receivable->name)->toBe('Post-Dated Checks Receivable')
        ->and($receivable->type)->toBe('asset')
        ->and($receivable->sub_type)->toBe('current_asset')
        ->and($receivable->normal_balance)->toBe('debit')
        ->and($receivable->level)->toBe(3)
        ->and($receivable->is_cash_flow)->toBeFalse()
        ->and($receivable->parent?->code)->toBe('11000')
        ->and((int) Setting::get('giro_receivable_account_id'))->toBe($receivable->id)
        ->and($payable->name)->toBe('Post-Dated Checks Payable')
        ->and($payable->type)->toBe('liability')
        ->and($payable->sub_type)->toBe('current_liability')
        ->and($payable->normal_balance)->toBe('credit')
        ->and($payable->level)->toBe(3)
        ->and($payable->is_cash_flow)->toBeFalse()
        ->and($payable->parent?->code)->toBe('21000')
        ->and((int) Setting::get('giro_payable_account_id'))->toBe($payable->id);

    $this->seed(CoaSeeder::class);

    expect(Account::query()->where('coa_version_id', $coa->id)->where('code', '11150')->count())->toBe(1)
        ->and(Account::query()->where('coa_version_id', $coa->id)->where('code', '21170')->count())->toBe(1);
});

test('Stage 1 AR receive posts Dr 11150 / Cr 11200, links statutory journal, and settles invoice', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    Sanctum::actingAs(pdcUser($world['branch']));

    $response = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.direction', 'receivable')
        ->assertJsonPath('data.status', 'received')
        ->assertJsonPath('data.document_number', 'GM-AR-2026-0001')
        ->assertJsonPath('data.amount', '1000000.00')
        ->assertJsonPath('data.base_amount', '1000000.00')
        ->assertJsonPath('data.currency_code', 'IDR')
        ->assertJsonPath('data.allocations.0.allocated_amount', '1000000.00')
        ->assertJsonPath('data.journals.0.stage', 'received')
        ->assertJsonPath('data.journals.0.book_code', 'STATUTORY');

    $check = PostDatedCheck::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    expect($check->ulid)->toHaveLength(26)
        ->and($check->company_id)->toBe($world['company']->id)
        ->and($check->branch_id)->toBe($world['branch']->id)
        ->and($check->issue_date->toDateString())->toBe('2026-06-01')
        ->and($check->maturity_date->toDateString())->toBe('2026-07-01');

    $link = PostDatedCheckJournal::query()->where('post_dated_check_id', $check->id)->firstOrFail();

    expect($link->stage)->toBe('received')
        ->and($link->book_code)->toBe('STATUTORY');

    $journal = JournalEntry::query()->with('lines.account')->findOrFail($link->journal_entry_id);
    $lines = pdcJournalLinesByCode($journal);

    expect($journal->status)->toBe('posted')
        ->and($journal->entry_date->toDateString())->toBe('2026-06-01')
        ->and($journal->branch_id)->toBe($world['branch']->id)
        ->and($journal->source_type)->toBe(PostDatedCheck::class)
        ->and((string) $lines['11150']->debit)->toBe('1000000.00')
        ->and((string) $lines['11150']->credit)->toBe('0.00')
        ->and((string) $lines['11200']->debit)->toBe('0.00')
        ->and((string) $lines['11200']->credit)->toBe('1000000.00')
        ->and($journal->isBalanced())->toBeTrue()
        ->and($journal->lines->every(fn ($line): bool => (int) $line->branch_id === $world['branch']->id))->toBeTrue();

    $allocation = PostDatedCheckAllocation::query()->where('post_dated_check_id', $check->id)->firstOrFail();

    expect($allocation->customer_invoice_id)->toBe($invoice->id)
        ->and($allocation->supplier_bill_id)->toBeNull()
        ->and((string) $allocation->allocated_amount)->toBe('1000000.00')
        ->and((string) $allocation->allocated_base_amount)->toBe('1000000.00');

    $invoice->refresh();

    expect((string) $invoice->amount_received)->toBe('1000000.00')
        ->and((string) $invoice->amount_due)->toBe('0.00')
        ->and($invoice->status)->toBe('paid');

    // Tahap 1 non-kas: arus kas belum berubah.
    $reports = app(FinancialReportService::class);

    expect($reports->getCashNetChange($world['fiscalYear']->id, $world['branch']->id, $world['company']->id))->toEqual(0.0);
});

test('Stage 1 AP issue posts Dr 21100 / Cr 21170 and settles supplier bill', function () {
    $world = pdcWorld();
    $bill = pdcBill($world['branch'], $world['supplier']);
    Sanctum::actingAs(pdcUser($world['branch']));

    $response = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'payable',
        'supplier_id' => $world['supplier']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.direction', 'payable')
        ->assertJsonPath('data.status', 'received')
        ->assertJsonPath('data.document_number', 'GM-AP-2026-0001');

    $check = PostDatedCheck::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $link = PostDatedCheckJournal::query()->where('post_dated_check_id', $check->id)->firstOrFail();
    $journal = JournalEntry::query()->with('lines.account')->findOrFail($link->journal_entry_id);
    $lines = pdcJournalLinesByCode($journal);

    expect($link->stage)->toBe('received')
        ->and($link->book_code)->toBe('STATUTORY')
        ->and((string) $lines['21100']->debit)->toBe('1000000.00')
        ->and((string) $lines['21100']->credit)->toBe('0.00')
        ->and((string) $lines['21170']->debit)->toBe('0.00')
        ->and((string) $lines['21170']->credit)->toBe('1000000.00')
        ->and($journal->isBalanced())->toBeTrue();

    $bill->refresh();

    expect((string) $bill->amount_paid)->toBe('1000000.00')
        ->and((string) $bill->amount_due)->toBe('0.00')
        ->and($bill->status)->toBe('paid');
});

test('Stage 1b deposit transitions receivable to deposited with zero GL journal', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    Sanctum::actingAs(pdcUser($world['branch']));

    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $check = PostDatedCheck::query()->where('ulid', $ulid)->firstOrFail();
    $journalCount = JournalEntry::query()->count();
    $linkCount = PostDatedCheckJournal::query()->count();

    postJson("/api/post-dated-checks/{$ulid}/deposit", [
        'deposited_at' => '2026-06-10',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk()
        ->assertJsonPath('data.status', 'deposited')
        ->assertJsonPath('data.deposited_at', '2026-06-10')
        ->assertJsonPath('data.bank_account_id', $world['bank']->id);

    expect(JournalEntry::query()->count())->toBe($journalCount)
        ->and(PostDatedCheckJournal::query()->count())->toBe($linkCount)
        ->and($check->fresh()->status)->toBe('deposited');

    // Setor giro AP (payable) tidak diizinkan.
    $bill = pdcBill($world['branch'], $world['supplier']);
    $payableUlid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'payable',
        'supplier_id' => $world['supplier']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/post-dated-checks/{$payableUlid}/deposit", [
        'deposited_at' => '2026-06-10',
        'bank_account_id' => $world['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');
});

test('Stage 2 clear posts bank movement and cash flow is recognized only at clearing', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    Sanctum::actingAs(pdcUser($world['branch']));

    $reports = app(FinancialReportService::class);
    $fy = $world['fiscalYear']->id;
    $branchId = $world['branch']->id;
    $companyId = $world['company']->id;

    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $check = PostDatedCheck::query()->where('ulid', $ulid)->firstOrFail();

    expect($reports->getCashNetChange($fy, $branchId, $companyId))->toEqual(0.0);

    postJson("/api/post-dated-checks/{$ulid}/clear", [
        'cleared_date' => '2026-07-01',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk()
        ->assertJsonPath('data.status', 'cleared')
        ->assertJsonPath('data.cleared_date', '2026-07-01');

    $link = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $check->id)
        ->where('stage', 'cleared')
        ->firstOrFail();
    $journal = JournalEntry::query()->with('lines.account')->findOrFail($link->journal_entry_id);
    $lines = pdcJournalLinesByCode($journal);

    expect($link->book_code)->toBe('STATUTORY')
        ->and($journal->entry_date->toDateString())->toBe('2026-07-01')
        ->and((string) $lines['11110']->debit)->toBe('1000000.00')
        ->and((string) $lines['11150']->credit)->toBe('1000000.00')
        ->and($journal->isBalanced())->toBeTrue();

    expect($reports->getCashNetChange($fy, $branchId, $companyId))->toEqual(1000000.0);

    $cashRows = collect($reports->getCashFlow($fy, $branchId, $companyId));
    $bankRow = $cashRows->firstWhere('code', '11110');

    expect($bankRow)->not->toBeNull()
        ->and($bankRow['inflow'])->toEqual(1000000.0)
        ->and($cashRows->firstWhere('code', '11150'))->toBeNull();

    // AP: Dr 21170 / Cr Bank.
    $bill = pdcBill($world['branch'], $world['supplier']);
    $payableUlid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'payable',
        'supplier_id' => $world['supplier']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $payableCheck = PostDatedCheck::query()->where('ulid', $payableUlid)->firstOrFail();

    expect($reports->getCashNetChange($fy, $branchId, $companyId))->toEqual(1000000.0);

    postJson("/api/post-dated-checks/{$payableUlid}/clear", [
        'cleared_date' => '2026-07-02',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk()->assertJsonPath('data.status', 'cleared');

    $payableLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $payableCheck->id)
        ->where('stage', 'cleared')
        ->firstOrFail();
    $payableJournal = JournalEntry::query()->with('lines.account')->findOrFail($payableLink->journal_entry_id);
    $payableLines = pdcJournalLinesByCode($payableJournal);

    expect((string) $payableLines['21170']->debit)->toBe('1000000.00')
        ->and((string) $payableLines['11110']->credit)->toBe('1000000.00')
        ->and($payableJournal->isBalanced())->toBeTrue()
        ->and($reports->getCashNetChange($fy, $branchId, $companyId))->toEqual(0.0);
});

test('Stage 3 bounce keeps Stage 1 journal, posts reversal, and restores invoice overdue status', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer'], [
        'due_date' => '2026-05-31',
    ]);
    Sanctum::actingAs(pdcUser($world['branch']));

    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $check = PostDatedCheck::query()->where('ulid', $ulid)->firstOrFail();
    $stageOneLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $check->id)
        ->where('stage', 'received')
        ->firstOrFail();
    $stageOneJournalId = $stageOneLink->journal_entry_id;

    expect($invoice->fresh()->status)->toBe('paid');

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-06-10',
        'bounce_reason' => 'Dana tidak cukup',
    ])->assertOk()
        ->assertJsonPath('data.status', 'bounced')
        ->assertJsonPath('data.bounced_date', '2026-06-10')
        ->assertJsonPath('data.bounce_reason', 'Dana tidak cukup');

    // Jurnal tahap 1 tidak dihapus; tautan tahap 1 dan tahap 3 sama-sama ada.
    expect(JournalEntry::query()->find($stageOneJournalId))->not->toBeNull()
        ->and(PostDatedCheckJournal::query()->where('post_dated_check_id', $check->id)->count())->toBe(2);

    $bouncedLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $check->id)
        ->where('stage', 'bounced')
        ->firstOrFail();
    $reversal = JournalEntry::query()->with('lines.account')->findOrFail($bouncedLink->journal_entry_id);
    $reversalLines = pdcJournalLinesByCode($reversal);

    expect($bouncedLink->book_code)->toBe('STATUTORY')
        ->and($bouncedLink->journal_entry_id)->not->toBe($stageOneJournalId)
        ->and($reversal->entry_date->toDateString())->toBe('2026-06-10')
        ->and($reversal->source_type)->toBe(PostDatedCheck::class)
        ->and((string) $reversalLines['11150']->debit)->toBe('0.00')
        ->and((string) $reversalLines['11150']->credit)->toBe('1000000.00')
        ->and((string) $reversalLines['11200']->debit)->toBe('1000000.00')
        ->and((string) $reversalLines['11200']->credit)->toBe('0.00')
        ->and($reversal->isBalanced())->toBeTrue();

    $invoice->refresh();

    expect((string) $invoice->amount_received)->toBe('0.00')
        ->and((string) $invoice->amount_due)->toBe('1000000.00')
        ->and($invoice->status)->toBe('overdue');

    // Bounce ganda dan clear setelah bounce ditolak 422 tanpa jurnal tambahan.
    $journalCount = JournalEntry::query()->count();

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-06-11',
        'bounce_reason' => 'Tolakan ulang',
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');

    postJson("/api/post-dated-checks/{$ulid}/clear", [
        'cleared_date' => '2026-06-12',
        'bank_account_id' => $world['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');

    expect(JournalEntry::query()->count())->toBe($journalCount);
});

test('Stage 3 bounce on non-past-due invoice reverts to sent and AP bill reverts to overdue', function () {
    $world = pdcWorld();
    Sanctum::actingAs(pdcUser($world['branch']));

    // Invoice belum jatuh tempo (due_date 2026-07-01 > test now 2026-06-15).
    $invoice = pdcInvoice($world['branch'], $world['customer'], [
        'due_date' => '2026-07-01',
    ]);

    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-06-10',
        'bounce_reason' => 'Rekening ditutup',
    ])->assertOk();

    expect($invoice->fresh()->status)->toBe('sent')
        ->and((string) $invoice->fresh()->amount_due)->toBe('1000000.00');

    // AP bill lewat jatuh tempo -> kembali overdue.
    $bill = pdcBill($world['branch'], $world['supplier'], [
        'due_date' => '2026-05-31',
    ]);

    $payableUlid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'payable',
        'supplier_id' => $world['supplier']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $payableCheck = PostDatedCheck::query()->where('ulid', $payableUlid)->firstOrFail();
    $stageOneLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $payableCheck->id)
        ->where('stage', 'received')
        ->firstOrFail();

    expect($bill->fresh()->status)->toBe('paid');

    postJson("/api/post-dated-checks/{$payableUlid}/bounce", [
        'bounced_date' => '2026-06-10',
        'bounce_reason' => 'Saldo tidak mencukupi',
    ])->assertOk();

    $bill->refresh();

    expect($bill->status)->toBe('overdue')
        ->and((string) $bill->amount_paid)->toBe('0.00')
        ->and((string) $bill->amount_due)->toBe('1000000.00');

    $bouncedLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $payableCheck->id)
        ->where('stage', 'bounced')
        ->firstOrFail();
    $reversal = JournalEntry::query()->with('lines.account')->findOrFail($bouncedLink->journal_entry_id);
    $lines = pdcJournalLinesByCode($reversal);

    expect($reversal->id)->not->toBe($stageOneLink->journal_entry_id)
        ->and((string) $lines['21170']->debit)->toBe('1000000.00')
        ->and((string) $lines['21100']->credit)->toBe('1000000.00')
        ->and($reversal->isBalanced())->toBeTrue();

    // Clear setelah bounce juga ditolak.
    postJson("/api/post-dated-checks/{$payableUlid}/clear", [
        'cleared_date' => '2026-06-12',
        'bank_account_id' => $world['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');
});

test('Stage 3 bounce reverses Stage 1 FX line identically for foreign currency giro', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer'], [
        'due_date' => '2026-07-01',
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'subtotal' => 100,
        'grand_total' => 100,
        'amount_due' => 100,
    ]);
    Sanctum::actingAs(pdcUser($world['branch']));

    $response = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'currency_code' => 'USD',
        'exchange_rate' => '16000.000000',
        'amount' => '100.00',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '100.00'],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.base_amount', '1600000.00')
        ->assertJsonPath('data.exchange_rate', '16000.000000');

    $ulid = $response->json('data.ulid');
    $check = PostDatedCheck::query()->where('ulid', $ulid)->firstOrFail();
    $stageOneLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $check->id)
        ->where('stage', 'received')
        ->firstOrFail();
    $stageOneJournal = JournalEntry::query()->with('lines.account')->findOrFail($stageOneLink->journal_entry_id);
    $stageOneLines = pdcJournalLinesByCode($stageOneJournal);

    expect((string) $stageOneLines['11150']->debit)->toBe('1600000.00')
        ->and((string) $stageOneLines['11200']->credit)->toBe('1550000.00')
        ->and((string) $stageOneLines['71100']->credit)->toBe('50000.00')
        ->and($stageOneJournal->isBalanced())->toBeTrue();

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-06-12',
        'bounce_reason' => 'Tolakan bank',
    ])->assertOk()->assertJsonPath('data.status', 'bounced');

    $bouncedLink = PostDatedCheckJournal::query()
        ->where('post_dated_check_id', $check->id)
        ->where('stage', 'bounced')
        ->firstOrFail();
    $reversal = JournalEntry::query()->with('lines.account')->findOrFail($bouncedLink->journal_entry_id);
    $reversalLines = pdcJournalLinesByCode($reversal);

    expect((string) $reversalLines['11150']->credit)->toBe('1600000.00')
        ->and((string) $reversalLines['11200']->debit)->toBe('1550000.00')
        ->and((string) $reversalLines['71100']->debit)->toBe('50000.00')
        ->and($reversal->isBalanced())->toBeTrue();

    $invoice->refresh();

    expect((string) $invoice->amount_received)->toBe('0.00')
        ->and((string) $invoice->amount_due)->toBe('100.00')
        ->and($invoice->status)->toBe('sent');
});

test('clear rejects already cleared or bounced giro with 422 domain error', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    Sanctum::actingAs(pdcUser($world['branch']));

    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/post-dated-checks/{$ulid}/clear", [
        'cleared_date' => '2026-07-01',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk();

    postJson("/api/post-dated-checks/{$ulid}/clear", [
        'cleared_date' => '2026-07-02',
        'bank_account_id' => $world['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-07-03',
        'bounce_reason' => 'Tolakan setelah cair',
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.invalid_status');
});

test('create rejects ineligible documents, mismatched allocations, and invalid dates', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    $otherCustomer = Customer::factory()->create(['branch_id' => $world['branch']->id]);
    $otherInvoice = pdcInvoice($world['branch'], $otherCustomer);
    $paidInvoice = pdcInvoice($world['branch'], $world['customer'], [
        'status' => 'paid',
        'amount_received' => 1000000,
        'amount_due' => 0,
    ]);
    $bill = pdcBill($world['branch'], $world['supplier']);
    Sanctum::actingAs(pdcUser($world['branch']));

    // Tanggal jatuh tempo sebelum tanggal terbit.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'maturity_date' => '2026-05-31',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(422);

    // Total alokasi tidak sama dengan nominal giro.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '500000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // Alokasi melebihi sisa tagihan.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'amount' => '1200000.00',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1200000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // Faktur milik pelanggan lain.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $otherInvoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // Faktur sudah lunas.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $paidInvoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // Arah receivable tidak boleh mengalokasikan supplier bill.
    postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // Deposit tanpa akun bank dan bounce tanpa alasan ditolak validasi 422.
    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/post-dated-checks/{$ulid}/deposit", [
        'deposited_at' => '2026-06-10',
    ])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.bank_account_required');

    postJson("/api/post-dated-checks/{$ulid}/bounce", [
        'bounced_date' => '2026-06-10',
    ])->assertStatus(422);
});

test('service-level validation errors resolve to module translations in en and id', function () {
    $world = pdcWorld();
    $invoice = pdcInvoice($world['branch'], $world['customer']);
    $service = app(PostDatedCheckService::class);
    $base = [
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'check_number' => 'CHK-000321',
        'issuer_bank_name' => 'Bank Nusantara',
        'issue_date' => '2026-06-01',
        'maturity_date' => '2026-07-01',
        'amount' => '1000000.00',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ];

    // [field pada error, override payload, kunci terjemahan, replacement]
    $cases = [
        ['customer_id', ['customer_id' => null], 'post_dated_check.customer_required', []],
        ['supplier_id', ['direction' => 'payable', 'customer_id' => null, 'supplier_id' => null], 'post_dated_check.supplier_required', []],
        ['amount', ['amount' => '0'], 'post_dated_check.amount_invalid', []],
        ['amount', ['amount' => 'abc'], 'post_dated_check.field_numeric', ['attribute' => 'amount']],
        ['allocations', ['allocations' => [['customer_invoice_id' => $invoice->id, 'allocated_amount' => '0']]], 'post_dated_check.allocation_amount_invalid', []],
        ['direction', ['direction' => 'sideways'], 'post_dated_check.direction_invalid', []],
    ];

    foreach (['en', 'id'] as $locale) {
        app()->setLocale($locale);

        foreach ($cases as [$field, $overrides, $key, $replace]) {
            $errors = [];

            try {
                $service->create(array_merge($base, $overrides), $world['company']->id, $world['branch']->id);
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
            }

            expect($errors)->toHaveKey($field)
                ->and($errors[$field][0])->toBe(__($key, $replace, $locale))
                ->and($errors[$field][0])->not->toBe($key);
        }
    }

    // Katalog id terdaftar: salinan Indonesia berbeda dari Inggris (bukan fallback locale).
    expect(__('post_dated_check.customer_required', [], 'id'))
        ->not->toBe(__('post_dated_check.customer_required', [], 'en'));
});

test('store resolves the branch from user scope, request, then employment, and rejects when unresolvable', function () {
    $world = pdcWorld();
    $bandung = Branch::factory()->create([
        'company_id' => $world['company']->id,
        'name' => 'Cabang Bandung',
    ]);

    $store = static fn (?int $branchId, ?Branch $invoiceBranch = null) => postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'branch_id' => $branchId,
        'direction' => 'receivable',
        'customer_id' => $world['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => pdcInvoice($invoiceBranch ?? $world['branch'], $world['customer'])->id, 'allocated_amount' => '1000000.00'],
        ],
    ]));
    $branchOf = static fn (string $ulid): int => (int) PostDatedCheck::query()->where('ulid', $ulid)->value('branch_id');

    // Scope: user terikat satu cabang dipaksa ke cabangnya meski payload kosong.
    Sanctum::actingAs(pdcUser($world['branch']));
    expect($branchOf($store(null)->assertCreated()->json('data.ulid')))->toBe($world['branch']->id);

    // Fallback kepegawaian: view_all_branches tanpa branch_id memakai cabang employment saat ini.
    Sanctum::actingAs(pdcUser($bandung, ['view_all_branches']));
    expect($branchOf($store(null, $bandung)->assertCreated()->json('data.ulid')))->toBe($bandung->id);

    // Cabang permintaan dihormati untuk view_all_branches (mengalahkan cabang employment).
    expect($branchOf($store($world['branch']->id)->assertCreated()->json('data.ulid')))->toBe($world['branch']->id);

    // Tanpa scope, permintaan, maupun cabang employment: 422 domain error.
    Sanctum::actingAs(CreatesBranchScopedUser::make(null, ['post_dated_check'], ['post_dated_check.create']));
    $store(null)->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.branch_required');
});

test('uncleared AR giro consumes credit limit, blocks over-limit SalesOrder, frees after clearing, and bounce restores without double counting', function () {
    $world = pdcWorld();
    $customer = $world['customer']->fresh();
    $customer->update(['credit_limit' => '1500000.00']);
    $customer = $customer->fresh();
    $invoice = pdcInvoice($world['branch'], $customer, [
        'due_date' => '2026-07-01',
    ]);
    Sanctum::actingAs(pdcUser($world['branch']));

    $credit = app(CheckCustomerCreditLimitAction::class);

    expect($credit->execute($customer)['exposure'])->toBe('1000000.00');

    // Stage 1: giro menerima faktur; eksposur tetap 1.000.000 (sekali, bukan ganda).
    $ulid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $customer->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    expect($credit->execute($customer)['exposure'])->toBe('1000000.00');

    // Stage 1b deposit: giro belum cair tetap membebani batas kredit.
    postJson("/api/post-dated-checks/{$ulid}/deposit", [
        'deposited_at' => '2026-06-16',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk();

    expect($credit->execute($customer)['exposure'])->toBe('1000000.00');

    // Pesanan baru 600.000 melebihi limit 1.500.000 (1.000.000 + 600.000).
    $product = Product::factory()->create(['type' => 'service']);
    $order = SalesOrder::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'customer_id' => $customer->id,
        'status' => SalesOrder::STATUS_DRAFT,
        'subtotal' => '600000.00',
        'grand_total' => '600000.00',
        'billed_amount' => '0.00',
    ]);
    SalesOrderItem::factory()->service()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => '1.00',
        'unit_price' => '600000.00',
        'line_total' => '600000.00',
    ]);

    expect(fn () => app(ConfirmSalesOrderAction::class)->execute($order->refresh(), null))
        ->toThrow(ValidationException::class);
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_DRAFT);

    // Stage 2 clear: giro cair, batas kredit bebas; konfirmasi SO berhasil.
    postJson("/api/post-dated-checks/{$ulid}/clear", [
        'cleared_date' => '2026-07-01',
        'bank_account_id' => $world['bank']->id,
    ])->assertOk();

    expect($credit->execute($customer)['exposure'])->toBe('0.00');

    app(ConfirmSalesOrderAction::class)->execute($order->refresh(), null);

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED);

    // Bounce: giro batal cair, sisa faktur dipulihkan; eksposur dihitung sekali saja.
    $invoiceB = pdcInvoice($world['branch'], $customer, [
        'due_date' => '2026-07-01',
    ]);

    $bounceUlid = postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
        'direction' => 'receivable',
        'customer_id' => $customer->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceB->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/post-dated-checks/{$bounceUlid}/bounce", [
        'bounced_date' => '2026-06-20',
        'bounce_reason' => 'Dana tidak cukup',
    ])->assertOk();

    // 1.000.000 sisa faktur + 600.000 SO terkonfirmasi; giro bounced tidak dihitung lagi.
    expect($invoiceB->fresh()->status)->toBe('sent')
        ->and($credit->execute($customer)['exposure'])->toBe('1600000.00');
});

test('cross-company, cross-branch, ULID binding, and permissions are enforced', function () {
    $worldA = pdcWorld();
    $companyB = Company::factory()->create(['name' => 'PT Mitra Lintas', 'is_default' => false]);
    $worldB = pdcWorld($companyB);

    $invoiceA = pdcInvoice($worldA['branch'], $worldA['customer']);
    $invoiceB = pdcInvoice($worldB['branch'], $worldB['customer']);
    $userA = pdcUser($worldA['branch']);
    $userB = pdcUser($worldB['branch']);

    Sanctum::actingAs($userA);

    $ulidA = postJson('/api/post-dated-checks', pdcPayload($worldA['branch'], [
        'direction' => 'receivable',
        'customer_id' => $worldA['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceA->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    $checkA = PostDatedCheck::query()->where('ulid', $ulidA)->firstOrFail();

    // Dokumen perusahaan lain ditolak oleh service.
    postJson('/api/post-dated-checks', pdcPayload($worldA['branch'], [
        'direction' => 'receivable',
        'customer_id' => $worldA['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceB->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    // ULID binding: id numerik dan ULID acak -> 404.
    getJson("/api/post-dated-checks/{$ulidA}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulidA);
    getJson('/api/post-dated-checks/' . $checkA->id)->assertNotFound();
    getJson('/api/post-dated-checks/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

    // Perusahaan lain: daftar kosong, record -> 403.
    Sanctum::actingAs($userB);
    getJson('/api/post-dated-checks')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/post-dated-checks/{$ulidA}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/post-dated-checks/{$ulidA}/deposit", [
        'deposited_at' => '2026-06-10',
        'bank_account_id' => $worldA['bank']->id,
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/post-dated-checks/{$ulidA}/clear", [
        'cleared_date' => '2026-07-01',
        'bank_account_id' => $worldA['bank']->id,
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/post-dated-checks/{$ulidA}/bounce", [
        'bounced_date' => '2026-06-10',
        'bounce_reason' => 'Lintas perusahaan',
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/post-dated-checks', pdcPayload($worldA['branch'], [
        'direction' => 'receivable',
        'customer_id' => $worldA['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceA->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

    // Cabang lain dalam perusahaan yang sama: 404.
    $branchA2 = Branch::factory()->create([
        'company_id' => $worldA['company']->id,
        'name' => 'Cabang Bandung',
    ]);
    $customerA2 = Customer::factory()->create(['branch_id' => $branchA2->id]);
    $invoiceA2 = pdcInvoice($branchA2, $customerA2);
    $userA2 = pdcUser($branchA2);

    Sanctum::actingAs($userA2);
    $ulidA2 = postJson('/api/post-dated-checks', pdcPayload($branchA2, [
        'direction' => 'receivable',
        'customer_id' => $customerA2->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceA2->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertCreated()->json('data.ulid');

    Sanctum::actingAs($userA);
    getJson('/api/post-dated-checks')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $ulidA);
    getJson("/api/post-dated-checks/{$ulidA2}")->assertNotFound();
    postJson("/api/post-dated-checks/{$ulidA2}/deposit", [
        'deposited_at' => '2026-06-10',
        'bank_account_id' => $worldA['bank']->id,
    ])->assertNotFound();

    // Permission modul: tanpa izin 403, read-only boleh lihat tetapi tidak boleh membuat.
    $noPermission = createTestUserWithPermissions([]);
    Sanctum::actingAs($noPermission);
    getJson('/api/post-dated-checks')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    $readOnly = CreatesBranchScopedUser::make($worldA['branch']->id, ['post_dated_check']);
    Sanctum::actingAs($readOnly);
    getJson('/api/post-dated-checks')->assertOk();
    postJson('/api/post-dated-checks', pdcPayload($worldA['branch'], [
        'direction' => 'receivable',
        'customer_id' => $worldA['customer']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoiceA->id, 'allocated_amount' => '1000000.00'],
        ],
    ]))->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    $editOnly = CreatesBranchScopedUser::make($worldA['branch']->id, ['post_dated_check', 'post_dated_check.edit']);
    Sanctum::actingAs($editOnly);
    postJson("/api/post-dated-checks/{$ulidA}/deposit", [
        'deposited_at' => '2026-06-10',
        'bank_account_id' => $worldA['bank']->id,
    ])->assertOk()->assertJsonPath('data.status', 'deposited');
});

test('index filters giro by exact maturity date and by maturity range', function () {
    $world = pdcWorld();
    Sanctum::actingAs(pdcUser($world['branch']));

    $receive = static function (string $checkNumber, string $maturityDate) use ($world): string {
        $invoice = pdcInvoice($world['branch'], $world['customer']);

        return postJson('/api/post-dated-checks', pdcPayload($world['branch'], [
            'direction' => 'receivable',
            'customer_id' => $world['customer']->id,
            'check_number' => $checkNumber,
            'maturity_date' => $maturityDate,
            'allocations' => [
                ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
            ],
        ]))->assertCreated()->json('data.ulid');
    };

    $june = $receive('CHK-JUN-001', '2026-06-20');
    $july = $receive('CHK-JUL-001', '2026-07-01');
    $august = $receive('CHK-AUG-001', '2026-08-15');

    $ulidsFor = static fn (array $query): array => collect(
        getJson('/api/post-dated-checks?' . http_build_query($query))->assertOk()->json('data'),
    )->pluck('ulid')->all();

    // Urutan terbaru lebih dulu (id menurun); batas rentang bersifat inklusif.
    expect($ulidsFor([]))->toBe([$august, $july, $june])
        ->and($ulidsFor(['maturity_date' => '2026-07-01']))->toBe([$july])
        ->and($ulidsFor(['maturity_from' => '2026-07-01']))->toBe([$august, $july])
        ->and($ulidsFor(['maturity_to' => '2026-07-01']))->toBe([$july, $june])
        ->and($ulidsFor(['maturity_from' => '2026-06-25', 'maturity_to' => '2026-07-31']))->toBe([$july])
        ->and($ulidsFor(['maturity_date' => '2026-07-01', 'maturity_from' => '2026-07-02']))->toBe([])
        ->and($ulidsFor(['maturity_date' => '   ', 'maturity_from' => '', 'maturity_to' => '']))
        ->toBe([$august, $july, $june]);
});
