<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('customer-invoices');

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 09:00:00');

    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $makeAccount = fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => "Akun {$code}",
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $this->ar = $makeAccount('11200', 'asset', 'debit');
    $this->revenue = $makeAccount('41000', 'revenue', 'credit');
    $this->vatOutput = $makeAccount('21300', 'liability', 'credit');
    $this->vatInput = $makeAccount('11400', 'asset', 'debit');

    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->customer = Customer::factory()->active()->create(['branch_id' => $this->branch->id]);
    $this->group = TaxGroup::factory()->create([
        'company_id' => $this->company->id,
        'is_active' => true,
    ]);
    $this->outputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PPN-OUT-12-NL',
        'name' => 'PPN Keluaran 12% DPP Nilai Lain',
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $this->vatOutput->id,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'customer_invoice',
        'customer_invoice.create',
        'customer_invoice.edit',
        'tax_master',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $itemOverrides
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function citaxPayload(array $itemOverrides = [], array $overrides = []): array
{
    $test = test();

    return array_merge([
        'customer_id' => $test->customer->id,
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => $test->fiscalYear->id,
        'invoice_date' => '2026-03-15',
        'due_date' => '2026-04-14',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [array_merge([
            'account_id' => $test->revenue->id,
            'description' => 'Jasa implementasi sistem',
            'quantity' => 1,
            'unit_price' => 1000000,
            'discount_percent' => 0,
            'tax_percent' => 0,
        ], $itemOverrides)],
    ], $overrides);
}

/**
 * Saldo jurnal faktur per kode akun (debit dikurangi kredit).
 *
 * @return array<string, string>
 */
function citaxJournalBalances(CustomerInvoice $invoice): array
{
    expect($invoice->journalEntry)->not->toBeNull();

    return $invoice->journalEntry->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => bcsub((string) $line->debit, (string) $line->credit, 2),
        ])
        ->all();
}

test('migration adds nullable tax snapshot columns to customer invoice items', function () {
    expect(Schema::hasColumn('customer_invoice_items', 'tax_rule_id'))->toBeTrue()
        ->and(Schema::hasColumn('customer_invoice_items', 'dpp_multiplier_snapshot'))->toBeTrue()
        ->and(Schema::hasColumn('customer_invoice_items', 'dpp_amount'))->toBeTrue()
        ->and(Schema::hasColumn('customer_invoice_items', 'tax_amount'))->toBeTrue();
});

test('creates draft invoice with PMK 131/2024 output tax rule snapshot and clears it on manual update', function () {
    $response = postJson('/api/customer-invoices', citaxPayload([
        'quantity' => 2,
        'unit_price' => 500000,
        'discount_percent' => 10,
        'tax_percent' => 99,
        'tax_rule_id' => $this->outputRule->id,
    ]))->assertCreated();

    $response
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.discount_amount', '100000.00')
        ->assertJsonPath('data.tax_amount', '99000.00')
        ->assertJsonPath('data.grand_total', '999000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $this->outputRule->id)
        ->assertJsonPath('data.items.0.tax_rule.code', 'PPN-OUT-12-NL')
        ->assertJsonPath('data.items.0.tax_percent', '12.00')
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '825000.00')
        ->assertJsonPath('data.items.0.tax_amount', '99000.00')
        ->assertJsonPath('data.items.0.line_total', '999000.00');

    $invoice = CustomerInvoice::query()->findOrFail($response->json('data.id'));
    $item = $invoice->items()->sole();

    expect($item->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $item->dpp_amount)->toBe('825000.00')
        ->and((string) $item->tax_amount)->toBe('99000.00');

    $taxLine = $invoice->taxDocumentLines()->sole();

    expect($taxLine->tax_rule_id)->toBe($this->outputRule->id)
        ->and($taxLine->tax_type)->toBe('ppn_output')
        ->and((string) $taxLine->base_amount)->toBe('900000.00')
        ->and((string) $taxLine->dpp_amount)->toBe('825000.00')
        ->and((string) $taxLine->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $taxLine->tax_amount)->toBe('99000.00');

    putJson("/api/customer-invoices/{$invoice->ulid}", [
        'items' => [[
            'account_id' => $this->revenue->id,
            'description' => 'Jasa implementasi sistem',
            'quantity' => 1,
            'unit_price' => 1000000,
            'discount_percent' => 0,
            'tax_percent' => 11,
            'tax_rule_id' => null,
        ]],
    ])->assertOk()
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', null)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', null)
        ->assertJsonPath('data.items.0.dpp_amount', null)
        ->assertJsonPath('data.items.0.tax_amount', null);
});

test('posts tax document lines and balanced journal for sent invoice with tax rule snapshot', function () {
    $response = postJson('/api/customer-invoices', citaxPayload([
        'quantity' => 2,
        'unit_price' => 500000,
        'discount_percent' => 10,
        'tax_rule_id' => $this->outputRule->id,
    ], ['status' => 'sent']))->assertCreated();

    $invoice = CustomerInvoice::query()->findOrFail($response->json('data.id'));

    expect($invoice->journal_entry_id)->not->toBeNull()
        ->and($invoice->taxDocumentLines()->sole()->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $invoice->taxDocumentLines()->sole()->base_amount)->toBe('900000.00')
        ->and((string) $invoice->taxDocumentLines()->sole()->tax_amount)->toBe('99000.00')
        ->and(citaxJournalBalances($invoice))->toEqual([
            '11200' => '999000.00',
            '41000' => '-900000.00',
            '21300' => '-99000.00',
        ]);

    $item = $invoice->items()->sole();

    expect((string) $item->dpp_amount)->toBe('825000.00')
        ->and((string) $item->tax_amount)->toBe('99000.00')
        ->and((string) $invoice->subtotal)->toBe('1000000.00')
        ->and((string) $invoice->discount_amount)->toBe('100000.00')
        ->and((string) $invoice->tax_amount)->toBe('99000.00')
        ->and((string) $invoice->grand_total)->toBe('999000.00')
        ->and((string) $invoice->amount_due)->toBe('999000.00');
});

test('handles inclusive PMK 131/2024 tax rule with balanced header and journal', function () {
    $inclusiveRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PPN-OUT-12-NL-INCL',
        'name' => 'PPN Keluaran 12% DPP Nilai Lain Termasuk',
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => true,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $this->vatOutput->id,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);

    $response = postJson('/api/customer-invoices', citaxPayload([
        'quantity' => 1,
        'unit_price' => 100000,
        'tax_rule_id' => $inclusiveRule->id,
    ], ['status' => 'sent']))->assertCreated();

    $response
        ->assertJsonPath('data.subtotal', '90090.09')
        ->assertJsonPath('data.tax_amount', '9909.91')
        ->assertJsonPath('data.grand_total', '100000.00')
        ->assertJsonPath('data.items.0.dpp_amount', '82582.58')
        ->assertJsonPath('data.items.0.tax_amount', '9909.91')
        ->assertJsonPath('data.items.0.line_total', '100000.00');

    $invoice = CustomerInvoice::query()->findOrFail($response->json('data.id'));

    expect(citaxJournalBalances($invoice))->toEqual([
        '11200' => '100000.00',
        '41000' => '-90090.09',
        '21300' => '-9909.91',
    ]);
});

test('legacy invoice items without tax_rule_id keep manual tax_percent behavior', function () {
    $response = postJson('/api/customer-invoices', citaxPayload([
        'quantity' => 10,
        'unit_price' => 100000,
        'tax_percent' => 11,
    ], ['status' => 'sent']))->assertCreated();

    $response
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', null)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', null)
        ->assertJsonPath('data.items.0.dpp_amount', null)
        ->assertJsonPath('data.items.0.tax_amount', null);

    $invoice = CustomerInvoice::query()->findOrFail($response->json('data.id'));

    expect($invoice->taxDocumentLines()->sole()->tax_rule_id)->toBe($this->outputRule->id)
        ->and(citaxJournalBalances($invoice))->toEqual([
            '11200' => '1110000.00',
            '41000' => '-1000000.00',
            '21300' => '-110000.00',
        ]);
});

test('rejects unapproved U6, wrong-direction, invalid, and cross-company tax_rule_id', function () {
    $unapproved = TaxRule::factory()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PPN-OUT-UNAPPROVED',
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.00000000',
        'is_withholding' => false,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    postJson('/api/customer-invoices', citaxPayload(['tax_rule_id' => $unapproved->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.tax_rule_id');

    $inputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PPN-IN-SALAH',
        'tax_type' => 'ppn_input',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.00000000',
        'account_id' => $this->vatInput->id,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    postJson('/api/customer-invoices', citaxPayload(['tax_rule_id' => $inputRule->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.tax_rule_id');

    $withholding = TaxRule::factory()->consultantApproved()->withholding()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PPH23-SALAH',
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    postJson('/api/customer-invoices', citaxPayload(['tax_rule_id' => $withholding->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.tax_rule_id');

    foreach ([999999, 'abc', true] as $invalidId) {
        postJson('/api/customer-invoices', citaxPayload(['tax_rule_id' => $invalidId]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.tax_rule_id');
    }

    $otherCompany = Company::factory()->create();
    $otherGroup = TaxGroup::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);
    $foreignRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $otherCompany->id,
        'tax_group_id' => $otherGroup->id,
        'code' => 'PPN-OUT-LUAR',
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.00000000',
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    postJson('/api/customer-invoices', citaxPayload(['tax_rule_id' => $foreignRule->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(CustomerInvoice::query()->count())->toBe(0);
});

test('sales tax rule picker returns approved output rules only', function () {
    $unapproved = TaxRule::factory()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PICK-OUT-UNAPPROVED',
        'tax_type' => 'ppn_output',
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);
    $inputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PICK-IN',
        'tax_type' => 'ppn_input',
        'account_id' => $this->vatInput->id,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);
    $withholding = TaxRule::factory()->consultantApproved()->withholding()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->group->id,
        'code' => 'PICK-WHT',
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    $codes = collect(
        getJson('/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_input&is_u6_approved=1')
            ->assertOk()
            ->json('data')
    )->pluck('code')->all();

    expect($codes)->toContain($this->outputRule->code)
        ->not->toContain($unapproved->code)
        ->not->toContain($inputRule->code)
        ->not->toContain($withholding->code);
});
