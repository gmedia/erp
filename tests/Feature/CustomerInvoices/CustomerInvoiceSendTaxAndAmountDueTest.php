<?php

use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('customer-invoices');

/*
 * Regresi #1993: mengirim faktur lewat PUT.
 *
 * 1. PUT dengan `items` membuat ulang baris faktur. Baris pajak harus ikut menunjuk baris yang baru; bila tidak,
 *    pendapatan dibukukan termasuk PPN lalu PPN ditambahkan lagi (piutang Rp1.220.000 untuk faktur Rp1.110.000).
 * 2. PUT tanpa `items` harus mengisi `amount_due`, yang selalu 0 selama draf.
 *
 * Grup pajak uji hanya memuat PPN keluaran, sehingga hasilnya tidak bergantung pada #1990 (PPN-STD bawaan juga
 * memuat ppn_input).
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
    $account = fn (string $code, string $type, string $normalBalance): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
    ]);

    $account('11200', 'asset', 'debit');
    $this->revenue = $account('41000', 'revenue', 'credit');
    $this->branch = Branch::factory()->create();
    $this->taxGroup = TaxGroup::factory()->create(['is_active' => true]);
    $this->vatRule = TaxRule::factory()->create([
        'tax_group_id' => $this->taxGroup->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'account_id' => $account('21300', 'liability', 'credit')->id,
        'effective_from' => '2025-01-01',
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'sales_order', 'sales_order.edit',
        'customer_invoice', 'customer_invoice.edit',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Faktur draf dari pesanan 10 unit x Rp100.000 yang sudah terkirim, lewat endpoint create-invoice.
 */
function sendTestDraftFromOrder(Branch $branch, Account $revenue, ?TaxGroup $taxGroup): CustomerInvoice
{
    $tax = $taxGroup !== null ? '110000.00' : '0.00';
    $total = bcadd('1000000.00', $tax, 2);

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $branch->id])->id,
        'status' => SalesOrder::STATUS_DELIVERED,
        'subtotal' => '1000000.00',
        'tax_amount' => $tax,
        'grand_total' => $total,
    ]);
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->finishedGood()->create(['branch_id' => $branch->id])->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
        'account_id' => $revenue->id,
        'quantity' => '10.00',
        'delivered_quantity' => '10.00',
        'unit_price' => '100000.00',
        'tax_group_id' => $taxGroup?->id,
        'tax_percent' => $taxGroup !== null ? '11.00' : '0.00',
        'tax_amount' => $tax,
        'line_total' => $total,
    ]);

    $id = postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertCreated()->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

/**
 * Payload yang dikirim form edit faktur: seluruh header dan seluruh baris hasil GET detail.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function sendTestFormPayload(CustomerInvoice $invoice, array $overrides = []): array
{
    $data = getJson("/api/customer-invoices/{$invoice->ulid}")->assertOk()->json('data');

    return [
        ...Arr::only($data, ['invoice_date', 'due_date', 'payment_terms', 'currency', 'status', 'notes']),
        'customer_id' => $data['customer']['id'],
        'branch_id' => $data['branch']['id'],
        'fiscal_year_id' => $data['fiscal_year']['id'],
        'items' => array_map(fn (array $item): array => Arr::only($item, [
            'product_id', 'unit_id', 'account_id', 'description', 'quantity', 'unit_price',
            'discount_percent', 'tax_percent', 'notes',
        ]), $data['items']),
        ...$overrides,
    ];
}

/**
 * Saldo jurnal faktur per kode akun (debit dikurangi kredit).
 *
 * @return array<int|string, string>
 */
function sendTestJournalBalances(CustomerInvoice $invoice): array
{
    expect($invoice->journalEntry)->not->toBeNull();

    return $invoice->journalEntry->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => bcsub((string) $line->debit, (string) $line->credit, 2),
        ])
        ->all();
}

/**
 * Setiap baris kena pajak punya tepat satu baris PPN, dan tidak ada baris pajak yang menunjuk baris yang sudah dihapus.
 */
function expectSendTestTaxLinesLinked(CustomerInvoice $invoice): void
{
    $taxableItemIds = $invoice->items()->where('tax_percent', '>', 0)->orderBy('id')->pluck('id')->all();

    expect($invoice->taxDocumentLines()->orderBy('taxable_item_id')->pluck('taxable_item_id')->all())
        ->toBe($taxableItemIds);
}

test('mengirim faktur kena pajak dari form edit membukukan piutang Rp1.110.000, bukan Rp1.220.000', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    expectSendTestTaxLinesLinked($invoice);

    putJson("/api/customer-invoices/{$invoice->ulid}", sendTestFormPayload($invoice, ['status' => 'sent']))
        ->assertOk()
        ->assertJsonPath('data.amount_due', '1110000.00');

    $invoice->refresh();

    expect(sendTestJournalBalances($invoice))->toEqual([
        '11200' => '1110000.00',
        '41000' => '-1000000.00',
        '21300' => '-110000.00',
    ])
        ->and((string) $invoice->subtotal)->toBe('1000000.00')
        ->and((string) $invoice->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and((string) $invoice->amount_due)->toBe('1110000.00');
    expectSendTestTaxLinesLinked($invoice);
});

test('mengirim faktur hanya dengan status mengisi amount_due', function (bool $taxed, string $total, array $balances) {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $taxed ? $this->taxGroup : null);
    expect((string) $invoice->amount_due)->toBe('0.00');

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])
        ->assertOk()
        ->assertJsonPath('data.amount_due', $total);

    $invoice->refresh();
    expectSendTestTaxLinesLinked($invoice);

    expect((string) $invoice->amount_due)->toBe($total)
        ->and((string) $invoice->grand_total)->toBe($total)
        ->and(sendTestJournalBalances($invoice))->toEqual($balances);
})->with([
    'dengan PPN' => [true, '1110000.00', ['11200' => '1110000.00', '41000' => '-1000000.00', '21300' => '-110000.00']],
    'tanpa PPN' => [false, '1000000.00', ['11200' => '1000000.00', '41000' => '-1000000.00']],
]);

test('draf yang diubah dulu lalu dikirim memakai pajak dari baris terbaru', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    $payload = sendTestFormPayload($invoice);
    $payload['items'][0]['quantity'] = 5;
    $payload['items'][] = [
        'account_id' => $this->revenue->id,
        'description' => 'Ongkos kirim',
        'quantity' => 1,
        'unit_price' => 50000,
        'tax_percent' => 0,
    ];

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    expectSendTestTaxLinesLinked($invoice);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    $invoice->refresh();

    expect(sendTestJournalBalances($invoice))->toEqual([
        '11200' => '605000.00',
        '41000' => '-550000.00',
        '21300' => '-55000.00',
    ])
        ->and((string) $invoice->tax_amount)->toBe('55000.00')
        ->and((string) $invoice->grand_total)->toBe('605000.00')
        ->and((string) $invoice->amount_due)->toBe('605000.00');
});

test('draf dengan baris pajak yatim dari versi lama diperbaiki saat dikirim hanya dengan status', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);

    // Keadaan setelah draf disunting di versi lama: baris dibuat ulang, baris pajak tertinggal.
    $line = $invoice->items()->sole();
    $recreated = $line->replicate();
    $line->delete();
    $recreated->save();
    expect($invoice->taxDocumentLines()->sole()->taxable_item_id)->not->toBe($recreated->id);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    $invoice->refresh();
    expectSendTestTaxLinesLinked($invoice);

    expect(sendTestJournalBalances($invoice))->toEqual([
        '11200' => '1110000.00',
        '41000' => '-1000000.00',
        '21300' => '-110000.00',
    ])->and((string) $invoice->amount_due)->toBe('1110000.00');
});

test('menghapus PPN dari semua baris menghapus baris pajak dan piutang tinggal Rp1.000.000', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    $payload = sendTestFormPayload($invoice, ['status' => 'sent']);
    $payload['items'][0]['tax_percent'] = 0;

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    $invoice->refresh();

    expect($invoice->taxDocumentLines()->count())->toBe(0)
        ->and(sendTestJournalBalances($invoice))->toEqual(['11200' => '1000000.00', '41000' => '-1000000.00'])
        ->and((string) $invoice->amount_due)->toBe('1000000.00');
});

test('total baris dan header mengikuti aturan pajak, bukan tarif nominal di form', function (array $rule, array $expected) {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    $this->vatRule->update($rule);
    $payload = sendTestFormPayload($invoice, ['status' => 'sent']);
    $payload['items'][0]['tax_percent'] = $rule['rate_percent'];

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    $invoice->refresh();

    expect((string) $invoice->items()->sole()->line_total)->toBe($expected['total'])
        ->and((string) $invoice->subtotal)->toBe($expected['subtotal'])
        ->and((string) $invoice->tax_amount)->toBe($expected['tax'])
        ->and((string) $invoice->grand_total)->toBe($expected['total'])
        ->and((string) $invoice->base_grand_total)->toBe($expected['total'])
        ->and((string) $invoice->amount_due)->toBe($expected['total'])
        ->and(sendTestJournalBalances($invoice))->toEqual([
            '11200' => $expected['total'],
            '41000' => bcmul($expected['subtotal'], '-1', 2),
            '21300' => bcmul($expected['tax'], '-1', 2),
        ]);
})->with([
    'DPP nilai lain 11/12 x 12%' => [
        ['rate_percent' => 12, 'dpp_multiplier' => 0.91666667],
        ['subtotal' => '1000000.00', 'tax' => '110000.00', 'total' => '1110000.00'],
    ],
    'harga termasuk PPN 11%' => [
        ['rate_percent' => 11, 'is_inclusive' => true],
        ['subtotal' => '900900.90', 'tax' => '99099.10', 'total' => '1000000.00'],
    ],
]);

test('faktur valas memakai kurs pajak KMK untuk baris pajak dan kurs komersial untuk jurnal', function () {
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    ExchangeRate::factory()->taxKmk()->create([
        'company_id' => $this->branch->company_id,
        'rate' => '15800.000000',
        'effective_from' => '2026-03-01',
    ]);
    $invoice = CustomerInvoice::factory()->create([
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'invoice_date' => '2026-03-10',
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'status' => 'draft',
        'sent_by' => null,
        'sent_at' => null,
        'amount_received' => 0,
    ]);
    $invoice->items()->create([
        'account_id' => $this->revenue->id,
        'description' => 'Langganan perangkat lunak',
        'quantity' => 1,
        'unit_price' => 100,
        'tax_percent' => 11,
        'line_total' => 111,
    ]);
    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $this->taxGroup->id, '2026-03-10', '15800');

    $payload = sendTestFormPayload($invoice, ['status' => 'sent', 'exchange_rate' => '15500']);
    $payload['items'][0]['quantity'] = 2;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    $invoice->refresh();
    expectSendTestTaxLinesLinked($invoice);

    $taxLine = $invoice->taxDocumentLines()->sole();

    expect((string) $taxLine->tax_amount)->toBe('22.00')
        ->and((string) $taxLine->tax_exchange_rate)->toBe('15800.000000')
        ->and((string) $taxLine->tax_amount_idr)->toBe('347600.00')
        ->and((string) $invoice->amount_due)->toBe('222.00')
        ->and((string) $invoice->base_grand_total)->toBe('3441000.00')
        ->and(sendTestJournalBalances($invoice))->toEqual([
            '11200' => '3441000.00',
            '41000' => '-3100000.00',
            '21300' => '-341000.00',
        ]);
});

test('menyimpan ulang faktur terkirim tidak mengganti baris, pajak, maupun nilainya', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    $itemIds = $invoice->items()->pluck('id')->all();
    $taxLines = $invoice->taxDocumentLines()->get()->toArray();

    // Aturan pajak yang berubah belakangan tidak boleh menyentuh faktur yang sudah dijurnal.
    $this->vatRule->update(['rate_percent' => 12]);
    $payload = sendTestFormPayload($invoice, ['notes' => 'Dikirim ulang lewat email']);
    $payload['items'][0]['description'] = 'Kabel jaringan Cat6';
    $payload['items'][0]['notes'] = 'Garansi 1 tahun';

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    $invoice->refresh();
    $line = $invoice->items()->sole();

    expect($invoice->items()->pluck('id')->all())->toBe($itemIds)
        ->and($invoice->taxDocumentLines()->get()->toArray())->toBe($taxLines)
        ->and($line->description)->toBe('Kabel jaringan Cat6')
        ->and($line->notes)->toBe('Garansi 1 tahun')
        ->and($line->sales_order_item_id)->not->toBeNull()
        ->and($invoice->notes)->toBe('Dikirim ulang lewat email')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and((string) $invoice->amount_due)->toBe('1110000.00');
});

test('menyimpan ulang faktur terkirim mengisi amount_due yang tersimpan 0 oleh versi lama', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    $invoice->refresh()->update(['amount_due' => 0, 'withholding_tax_amount' => 20000]);

    putJson("/api/customer-invoices/{$invoice->ulid}", sendTestFormPayload($invoice))->assertOk();

    expect((string) $invoice->refresh()->amount_due)->toBe('1090000.00');
});

test('baris kena pajak ditolak 422 bila grup pajaknya tidak punya aturan yang berlaku', function () {
    $invoice = sendTestDraftFromOrder($this->branch, $this->revenue, $this->taxGroup);
    $payload = sendTestFormPayload($invoice, ['status' => 'sent']);
    $this->vatRule->update(['effective_to' => '2026-02-28']);

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('customer_invoices.tax_rule_not_effective', ['date' => '2026-03-15'])]);

    $invoice->refresh();
    expectSendTestTaxLinesLinked($invoice);

    expect($invoice->status)->toBe('draft')
        ->and($invoice->journal_entry_id)->toBeNull()
        ->and((string) $invoice->grand_total)->toBe('1110000.00');
});
