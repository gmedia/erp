<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use Tests\Traits\CreatesBranchScopedUser;

/**
 * Fixture uang muka pelanggan (#2096). Pemanggil men-seed CoaSeeder (COA 2025 dan 2026) lebih dulu.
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
