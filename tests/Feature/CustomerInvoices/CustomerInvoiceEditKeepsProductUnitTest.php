<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Unit;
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
 * Regresi #2009: form edit faktur membaca `product_id`/`unit_id`, padahal detail mengirim `product: {id}` dan
 * `unit: {id}`. Akibatnya draf kehilangan produk dan satuan, dan faktur terkirim ditolak 422.
 *
 * Pemetaan form diuji di tests/frontend-unit/customer-invoice-source-links.test.mjs. Berkas ini menjaga sisi API:
 * bentuk detail yang dibaca form, dan payload form yang diterima PUT.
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
    $this->product = Product::factory()->finishedGood()->create(['branch_id' => $this->branch->id]);
    $this->unit = Unit::factory()->create();

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'customer_invoice', 'customer_invoice.create', 'customer_invoice.edit',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Faktur dengan satu baris produk dan satu baris jasa tanpa produk maupun satuan.
 */
function productUnitInvoice(string $status): CustomerInvoice
{
    $test = test();

    $id = postJson('/api/customer-invoices', [
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $test->branch->id])->id,
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => $test->fiscalYear->id,
        'invoice_date' => '2026-03-15',
        'due_date' => '2026-04-14',
        'currency' => 'IDR',
        'status' => $status,
        'items' => [
            [
                'product_id' => $test->product->id,
                'unit_id' => $test->unit->id,
                'account_id' => $test->revenue->id,
                'description' => 'Kabel jaringan Cat6',
                'quantity' => 4,
                'unit_price' => 100000,
            ],
            [
                'account_id' => $test->revenue->id,
                'description' => 'Jasa instalasi',
                'quantity' => 1,
                'unit_price' => 750000,
            ],
        ],
    ])->assertCreated()->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

/**
 * Payload yang dikirim form edit: id dari objek bersarang di detail, sebagai string (kosong bila tidak ada).
 *
 * @return array<string, mixed>
 */
function productUnitFormPayload(CustomerInvoice $invoice): array
{
    $data = getJson("/api/customer-invoices/{$invoice->ulid}")->assertOk()->json('data');

    return [
        ...Arr::only($data, ['invoice_date', 'due_date', 'currency', 'status']),
        'customer_id' => (string) $data['customer']['id'],
        'branch_id' => (string) $data['branch']['id'],
        'department_id' => (string) $data['department']['id'],
        'fiscal_year_id' => (string) $data['fiscal_year']['id'],
        'payment_terms' => (string) $data['payment_terms'],
        'notes' => (string) $data['notes'],
        'items' => array_map(fn (array $item): array => [
            'product_id' => (string) $item['product']['id'],
            'account_id' => (string) $item['account_id'],
            'unit_id' => (string) $item['unit']['id'],
            'description' => $item['description'],
            'quantity' => (float) $item['quantity'],
            'unit_price' => (float) $item['unit_price'],
            'discount_percent' => (float) $item['discount_percent'],
            'tax_percent' => (float) $item['tax_percent'],
            'sales_order_item_id' => (string) $item['sales_order_item_id'],
            'delivery_order_item_id' => (string) $item['delivery_order_item_id'],
            'notes' => (string) $item['notes'],
        ], $data['items']),
    ];
}

/**
 * Produk dan satuan tersimpan per baris: [produk, satuan].
 *
 * @return array<int, array{0: int|null, 1: int|null}>
 */
function productUnitStored(CustomerInvoice $invoice): array
{
    return $invoice->items()->orderBy('id')->get()
        ->map(fn (CustomerInvoiceItem $line): array => [$line->product_id, $line->unit_id])
        ->all();
}

test('detail mengirim produk dan satuan baris sebagai objek yang dibaca form edit', function () {
    $invoice = productUnitInvoice('draft');

    getJson("/api/customer-invoices/{$invoice->ulid}")
        ->assertOk()
        ->assertJsonPath('data.items.0.product', ['id' => $this->product->id, 'name' => $this->product->name])
        ->assertJsonPath('data.items.0.unit', ['id' => $this->unit->id, 'name' => $this->unit->name])
        ->assertJsonPath('data.items.1.product', ['id' => null, 'name' => null])
        ->assertJsonPath('data.items.1.unit', ['id' => null, 'name' => null]);
});

test('menyimpan draf lewat form mempertahankan produk dan satuan setiap baris', function () {
    $invoice = productUnitInvoice('draft');

    $payload = productUnitFormPayload($invoice);
    $payload['items'][0]['quantity'] = 3;

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

    expect(productUnitStored($invoice))->toBe([
        [$this->product->id, $this->unit->id],
        [null, null],
    ])->and((string) $invoice->refresh()->grand_total)->toBe('1050000.00');
});

test('menyimpan ulang faktur terkirim yang memiliki baris produk diterima', function () {
    $invoice = productUnitInvoice('sent');
    $journalId = $invoice->journal_entry_id;

    $payload = productUnitFormPayload($invoice);
    $payload['notes'] = 'Kirim ke bagian keuangan';
    $payload['items'][0]['notes'] = 'Satu rol menyusul';

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.items.0.notes', 'Satu rol menyusul');

    expect($journalId)->not->toBeNull()
        ->and($invoice->refresh()->journal_entry_id)->toBe($journalId)
        ->and($invoice->notes)->toBe('Kirim ke bagian keuangan')
        ->and(productUnitStored($invoice))->toBe([
            [$this->product->id, $this->unit->id],
            [null, null],
        ]);
});

test('faktur terkirim tetap menolak produk atau satuan yang dikosongkan', function (string $field) {
    $invoice = productUnitInvoice('sent');

    $payload = productUnitFormPayload($invoice);
    $payload['items'][0][$field] = '';

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('posted_document.values_locked')]);

    expect(productUnitStored($invoice)[0])->toBe([$this->product->id, $this->unit->id]);
})->with(['produk' => 'product_id', 'satuan' => 'unit_id']);
