<?php

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

/**
 * Fixture uang muka pelanggan (#2096) dan pemakaiannya untuk faktur (#2097). Pemanggil men-seed CoaSeeder (COA 2025 dan 2026) lebih dulu.
 */
const CDP_PERMISSIONS = [
    'customer_down_payment',
    'customer_down_payment.create',
    'customer_down_payment.edit',
    'customer_down_payment.delete',
];

function cdpAccount(string $code, string $coaName = 'COA 2026 Enhanced'): Account
{
    return Account::query()
        ->where('coa_version_id', CoaVersion::query()->where('name', $coaName)->value('id'))
        ->where('code', $code)
        ->sole();
}

function cdpBranch(?Company $company = null): Branch
{
    return Branch::factory()->create($company !== null ? ['company_id' => $company->id] : []);
}

/**
 * @param  list<string>  $permissions
 */
function cdpUser(?Branch $branch, array $permissions = CDP_PERMISSIONS): User
{
    return CreatesBranchScopedUser::make($branch?->id, $permissions);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cdpPayload(Branch $branch, array $overrides = []): array
{
    return [
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'branch_id' => $branch->id,
        'dp_date' => '2026-06-10',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => cdpAccount('11110')->id,
        'currency' => 'IDR',
        'amount' => '10000000.00',
        ...$overrides,
    ];
}

/**
 * Grup pajak dengan satu aturan PPN keluaran. Tarif di sini data uji.
 *
 * @param  array<string, mixed>  $rule
 */
function cdpTaxGroup(array $rule = [], ?Company $company = null): TaxGroup
{
    $owner = $company !== null ? ['company_id' => $company->id] : [];
    $group = TaxGroup::factory()->create($owner);

    TaxRule::factory()->create([
        ...$owner,
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_multiplier' => '0.91666667',
        'account_id' => cdpAccount('21300')->id,
        'effective_from' => '2026-01-01',
        ...$rule,
    ]);

    return $group;
}

function cdpFind(string $ulid): CustomerDownPayment
{
    return CustomerDownPayment::query()->where('ulid', $ulid)->sole();
}

/**
 * Baris jurnal per kode akun: [debit, kredit].
 *
 * @return array<string, array{0: string, 1: string}>
 */
function cdpJournalLines(JournalEntry $journal): array
{
    return $journal->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => [(string) $line->debit, (string) $line->credit],
        ])
        ->all();
}

/**
 * Uang muka yang dibuat dan dikonfirmasi lewat API, jadi jurnalnya ada.
 *
 * @param  array<string, mixed>  $overrides
 */
function cdpConfirmed(Branch $branch, array $overrides = []): CustomerDownPayment
{
    $ulid = postJson('/api/customer-down-payments', cdpPayload($branch, $overrides))->assertCreated()->json('data.ulid');
    postJson("/api/customer-down-payments/{$ulid}/confirm")->assertOk();

    return cdpFind($ulid);
}

/**
 * Faktur terkirim milik pelanggan uang muka, dengan jurnal piutang sebesar grand total. PPN hanya ada di header.
 *
 * @param  array<string, mixed>  $overrides
 */
function cdpInvoice(CustomerDownPayment $downPayment, string $grandTotal, array $overrides = []): CustomerInvoice
{
    $invoice = CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-2026-' . fake()->unique()->numerify('######'),
        'customer_id' => $downPayment->customer_id,
        'branch_id' => $downPayment->branch_id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_date' => '2026-06-11',
        'due_date' => '2026-07-11',
        'subtotal' => $grandTotal,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $grandTotal,
        'amount_received' => '0.00',
        'amount_due' => $grandTotal,
        ...$overrides,
    ]);
    $invoice->items()->create([
        'account_id' => cdpAccount('41000')->id,
        'description' => 'Jasa instalasi',
        'quantity' => 1,
        'unit_price' => $grandTotal,
        'line_total' => $grandTotal,
    ]);
    app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    return $invoice->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cdpApply(CustomerDownPayment $downPayment, CustomerInvoice $invoice, string $amount, array $overrides = []): TestResponse
{
    return postJson("/api/customer-down-payments/{$downPayment->ulid}/allocations", [
        'customer_invoice_id' => $invoice->id,
        'amount' => $amount,
        ...$overrides,
    ]);
}

function cdpReverse(CustomerDownPaymentAllocation $allocation): TestResponse
{
    return postJson(
        "/api/customer-down-payments/{$allocation->customerDownPayment->ulid}/allocations/{$allocation->ulid}/reverse",
        ['reason' => 'Salah pilih faktur'],
    );
}

/** Pemakaian terakhir yang tersimpan. */
function cdpLastAllocation(): CustomerDownPaymentAllocation
{
    return CustomerDownPaymentAllocation::query()->latest('id')->firstOrFail();
}

/**
 * Saldo akun (debit - kredit) dari jurnal terposting sampai $asOf.
 */
function cdpLedgerBalance(string $code, string $asOf, ?int $branchId = null): string
{
    $lines = JournalEntryLine::query()
        ->whereHas('account', fn ($query) => $query->where('code', $code))
        ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted')->whereDate('entry_date', '<=', $asOf))
        ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId));

    return bcsub((string) $lines->sum('debit'), (string) $lines->sum('credit'), 2);
}
