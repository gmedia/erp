<?php

use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Actions\Tax\TransitionTaxInvoiceAction;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('customer-invoices');

/*
 * Regresi #2021: faktur yang dibuat langsung lewat POST /api/customer-invoices tidak pernah punya baris pajak, sehingga
 * PPN ikut dibukukan sebagai pendapatan dan faktur pajaknya tertahan di gerbang U6.
 *
 * Memakai grup bawaan PPN-STD yang memuat PPN keluaran DAN masukan: hanya PPN keluaran yang boleh terbentuk (#1990).
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 09:00:00');

    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $this->accounts = collect([
        '11200' => ['asset', 'debit'],
        '11400' => ['asset', 'debit'],
        '21300' => ['liability', 'credit'],
        '41000' => ['revenue', 'credit'],
    ])->map(fn (array $account, int|string $code): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => (string) $code,
        'type' => $account[0],
        'normal_balance' => $account[1],
        'is_active' => true,
    ]));

    seed(TaxRuleSeeder::class);
    $this->taxGroup = TaxGroup::query()->where('code', 'PPN-STD')->sole();
    $this->outputRule = $this->taxGroup->taxRules()->where('tax_type', 'ppn_output')->sole();

    $this->branch = Branch::factory()->create();
    $this->customer = Customer::factory()->active()->create(['branch_id' => $this->branch->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'customer_invoice', 'customer_invoice.create', 'customer_invoice.edit', 'customer_invoice.delete',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Faktur manual seperti yang dikirim form: persen pajak per baris, tanpa grup pajak. Bawaan 10 unit x Rp100.000.
 *
 * @param  list<int|float>  $taxPercents  satu baris per persen pajak
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function manualTaxPayload(array $taxPercents, array $overrides = []): array
{
    $test = test();

    return [
        'customer_id' => $test->customer->id,
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => $test->fiscalYear->id,
        'invoice_date' => '2026-03-15',
        'due_date' => '2026-04-14',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => array_map(fn (int|float $percent): array => [
            'account_id' => $test->accounts['41000']->id,
            'description' => 'Jasa pemasangan jaringan',
            'quantity' => 10,
            'unit_price' => 100000,
            'discount_percent' => 0,
            'tax_percent' => $percent,
        ], $taxPercents),
        ...$overrides,
    ];
}

function manualTaxInvoice(TestResponse $response): CustomerInvoice
{
    return CustomerInvoice::query()->findOrFail($response->assertCreated()->json('data.id'));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function manualTaxGroupWithRule(array $attributes): TaxGroup
{
    $rule = TaxRule::factory()->create([
        'tax_type' => 'ppn_output',
        'effective_from' => '2025-01-01',
        'account_id' => test()->accounts['21300']->id,
        ...$attributes,
    ]);

    return $rule->taxGroup;
}

/**
 * Saldo jurnal faktur per kode akun (debit dikurangi kredit).
 *
 * @return array<int|string, string>
 */
function manualTaxJournalBalances(CustomerInvoice $invoice): array
{
    expect($invoice->journalEntry)->not->toBeNull();

    return $invoice->journalEntry->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => bcsub((string) $line->debit, (string) $line->credit, 2),
        ])
        ->all();
}

test('faktur manual kena pajak punya baris PPN keluaran dan jurnal PPN 11%', function (bool $sentOnCreate) {
    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([11], [
        'status' => $sentOnCreate ? 'sent' : 'draft',
    ])));

    if (! $sentOnCreate) {
        putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    }

    $invoice->refresh();
    $taxLine = $invoice->taxDocumentLines()->sole();

    expect($taxLine->tax_type)->toBe('ppn_output')
        ->and($taxLine->tax_rule_id)->toBe($this->outputRule->id)
        ->and($taxLine->taxRule->taxGroup->company_id)->toBe($invoice->company_id)
        ->and($taxLine->taxable_item_id)->toBe($invoice->items()->sole()->id)
        ->and((string) $taxLine->base_amount)->toBe('1000000.00')
        ->and((string) $taxLine->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->subtotal)->toBe('1000000.00')
        ->and((string) $invoice->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and((string) $invoice->base_grand_total)->toBe('1110000.00')
        ->and((string) $invoice->amount_due)->toBe('1110000.00')
        ->and(manualTaxJournalBalances($invoice))->toEqual([
            '11200' => '1110000.00',
            '41000' => '-1000000.00',
            '21300' => '-110000.00',
        ]);
})->with([
    'langsung dikirim' => [true],
    'draf lalu dikirim' => [false],
]);

test('faktur manual tanpa pajak tidak punya baris PPN', function () {
    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([0], ['status' => 'sent'])));

    expect($invoice->taxDocumentLines()->count())->toBe(0)
        ->and((string) $invoice->tax_amount)->toBe('0.00')
        ->and((string) $invoice->amount_due)->toBe('1000000.00')
        ->and(manualTaxJournalBalances($invoice))->toEqual(['11200' => '1000000.00', '41000' => '-1000000.00']);
});

test('hanya baris kena pajak yang punya baris PPN pada faktur campuran', function () {
    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([11, 0], ['status' => 'sent'])));

    expect($invoice->taxDocumentLines()->sole()->taxable_item_id)->toBe($invoice->items()->where('tax_percent', '>', 0)->sole()->id)
        ->and(manualTaxJournalBalances($invoice))->toEqual([
            '11200' => '2110000.00',
            '41000' => '-2000000.00',
            '21300' => '-110000.00',
        ]);
});

test('grup pajak perusahaan lain ditolak 403 dan faktur tidak tersimpan', function () {
    $foreignGroup = manualTaxGroupWithRule(['company_id' => Company::factory()->create()->id, 'rate_percent' => 11]);

    postJson('/api/customer-invoices', manualTaxPayload([11], ['tax_group_id' => $foreignGroup->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(CustomerInvoice::query()->count())->toBe(0);
});

test('grup pajak yang dipilih mengalahkan grup yang tarifnya cocok', function () {
    $otherBase = manualTaxGroupWithRule(['rate_percent' => 12, 'dpp_multiplier' => 0.91666667]);

    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([11], [
        'status' => 'sent',
        'tax_group_id' => $otherBase->id,
    ])));

    expect($invoice->taxDocumentLines()->sole()->taxRule->tax_group_id)->toBe($otherBase->id)
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and(manualTaxJournalBalances($invoice)['21300'])->toBe('-110000.00');
});

test('grup pilihan tanpa aturan PPN keluaran ditolak 422 dan faktur tidak tersimpan', function (array $rule) {
    $group = manualTaxGroupWithRule($rule);

    postJson('/api/customer-invoices', manualTaxPayload([11], ['tax_group_id' => $group->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('customer_invoices.tax_rule_not_effective', ['date' => '2026-03-15'])]);

    expect(CustomerInvoice::query()->count())->toBe(0);
})->with([
    'hanya PPN masukan' => [['tax_type' => 'ppn_input', 'rate_percent' => 11]],
    'aturan sudah berakhir' => [['rate_percent' => 11, 'effective_to' => '2026-02-28']],
]);

test('tanpa grup yang cocok, faktur tersimpan sesuai input tanpa baris pajak yang ditebak', function (Closure $arrange, array $percents, string $total) {
    $arrange($this);

    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload($percents)));

    expect($invoice->taxDocumentLines()->count())->toBe(0)
        ->and((string) $invoice->grand_total)->toBe($total);
})->with([
    'grup PPN 11% hanya ada di perusahaan lain' => [
        fn (object $test) => $test->taxGroup->update(['company_id' => Company::factory()->create()->id]),
        [11],
        '1110000.00',
    ],
    'grup PPN nonaktif' => [fn (object $test) => $test->taxGroup->update(['is_active' => false]), [11], '1110000.00'],
    'harga aturan sudah termasuk PPN' => [fn (object $test) => $test->outputRule->update(['is_inclusive' => true]), [11], '1110000.00'],
    'tarif berbeda dari aturan' => [fn () => null, [5], '1050000.00'],
    'dua tarif dalam satu faktur' => [fn () => null, [11, 5], '2160000.00'],
]);

test('grup dipilih menurut tarif efektif dulu, lalu tarif nominal', function (int $percent, string $expected, string $tax) {
    $this->taxGroup->update(['is_active' => false]);
    $groups = [
        'DPP nilai lain' => manualTaxGroupWithRule(['rate_percent' => 12, 'dpp_multiplier' => 0.91666667]),
        'barang mewah' => manualTaxGroupWithRule(['rate_percent' => 12]),
    ];

    if ($expected === 'DPP nilai lain') {
        $groups['barang mewah']->update(['is_active' => false]);
    }

    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([$percent])));

    expect($invoice->taxDocumentLines()->sole()->taxRule->tax_group_id)->toBe($groups[$expected]->id)
        ->and((string) $invoice->tax_amount)->toBe($tax);
})->with([
    'ketik 11%, aturan 12% x 11/12' => [11, 'DPP nilai lain', '110000.00'],
    'ketik 12%, hanya ada aturan 12% x 11/12' => [12, 'DPP nilai lain', '110000.00'],
    'ketik 12%, ada aturan 12% penuh' => [12, 'barang mewah', '120000.00'],
]);

test('draf manual tanpa pajak yang diubah menjadi 11% mendapat baris PPN', function () {
    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([0])));

    putJson("/api/customer-invoices/{$invoice->ulid}", manualTaxPayload([11], ['status' => 'sent']))->assertOk();
    $invoice->refresh();

    expect($invoice->taxDocumentLines()->sole()->tax_type)->toBe('ppn_output')
        ->and(manualTaxJournalBalances($invoice))->toEqual([
            '11200' => '1110000.00',
            '41000' => '-1000000.00',
            '21300' => '-110000.00',
        ]);
});

test('menghapus draf manual ikut menghapus baris pajaknya', function () {
    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([11])));
    expect($invoice->taxDocumentLines()->count())->toBe(1);

    deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertNoContent();

    expect(TaxDocumentLine::query()->count())->toBe(0);
});

test('faktur pajak dari faktur manual lolos gerbang U6 dan terekspor ke Coretax', function () {
    Storage::fake(ExportStorage::privateDiskName());
    seed(CoretaxExportTemplateSeeder::class);
    $this->outputRule->update(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KONS-000001']);
    $this->branch->update(['npwp_16' => '0999999999999999']);
    $this->customer->update(['npwp_16' => '0123456789012345']);
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML)->sole();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KONS-000001'])->save();

    $invoice = manualTaxInvoice(postJson('/api/customer-invoices', manualTaxPayload([11], ['status' => 'sent'])));
    app(TransitionTaxInvoiceAction::class)->markReady(app(CreateTaxInvoiceAction::class)->execute([
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'tax_invoice_number' => 'FK-2026-0001',
        'tax_date' => '2026-03-15',
    ]));

    $batch = CoretaxExportBatch::factory()->create([
        'branch_id' => $this->branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ]);
    (new GenerateCoretaxExportBatchJob($batch->id))->handle(
        app(CoretaxBatchDatasetResolver::class),
        app(CoretaxXmlExporter::class),
        app(CoretaxCsvExporter::class),
    );
    $batch->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    $xml = simplexml_load_string((string) Storage::disk($batch->storage_disk)->get($batch->storage_path));
    $exported = $xml->ListOfTaxInvoice->TaxInvoice;

    expect((string) $exported->RefDesc)->toBe($invoice->invoice_number)
        ->and((string) $exported->ListOfGoodService->GoodService->TaxBase)->toBe('1000000')
        ->and((string) $exported->ListOfGoodService->GoodService->VAT)->toBe('110000');
});
