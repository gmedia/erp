<?php

use App\Actions\CustomerInvoices\DeleteDraftCustomerInvoiceAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('customer-invoices');

/*
 * Regresi #2006: menyunting faktur draf membuat ulang barisnya. Tautan ke baris pesanan dan surat jalan harus ikut
 * terbawa, karena sisa tagih per surat jalan dihitung dari baris faktur yang menautkannya.
 *
 * Regresi #2010: menghapus, membatalkan, atau mengurangi faktur draf harus mengembalikan kuantitasnya ke pesanan,
 * supaya bisa ditagih lagi. Sejak #2058 pembatalan faktur yang sudah dijurnal juga mengembalikannya.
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

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'sales_order', 'sales_order.edit',
        'customer_invoice', 'customer_invoice.create', 'customer_invoice.edit', 'customer_invoice.delete',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Pesanan dua baris (kabel 10 x Rp100.000 dan konektor 5 x Rp50.000) dengan dua surat jalan terkirim: yang pertama
 * membawa 4 kabel dan 5 konektor, yang kedua 6 kabel sisanya.
 *
 * @return array{order: SalesOrder, cable: SalesOrderItem, connector: SalesOrderItem, delivery: DeliveryOrder, secondDelivery: DeliveryOrder, deliveredCable: DeliveryOrderItem, deliveredConnector: DeliveryOrderItem}
 */
function sourceLinkDeliveredOrder(Branch $branch, FiscalYear $fiscalYear, Account $revenue): array
{
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $branch->id])->id,
        'status' => SalesOrder::STATUS_DELIVERED,
        'subtotal' => '1250000.00',
        'grand_total' => '1250000.00',
    ]);

    $orderLine = fn (string $description, string $quantity, string $unitPrice): SalesOrderItem => SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->finishedGood()->create(['branch_id' => $branch->id])->id,
        'warehouse_id' => $warehouse->id,
        'account_id' => $revenue->id,
        'description' => $description,
        'quantity' => $quantity,
        'delivered_quantity' => $quantity,
        'unit_price' => $unitPrice,
        'line_total' => bcmul($quantity, $unitPrice, 2),
    ]);
    $delivery = fn (): DeliveryOrder => DeliveryOrder::query()->create([
        'delivery_number' => 'DO-2026-' . fake()->unique()->numerify('######'),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'company_id' => $branch->company_id,
        'fiscal_year_id' => $fiscalYear->id,
        'delivery_date' => '2026-03-10',
        'status' => DeliveryOrder::STATUS_DISPATCHED,
    ]);
    $deliver = fn (DeliveryOrder $deliveryOrder, SalesOrderItem $line, string $quantity): DeliveryOrderItem => $deliveryOrder->items()->create([
        'sales_order_item_id' => $line->id,
        'product_id' => $line->product_id,
        'quantity_ordered' => $line->quantity,
        'quantity_delivered' => $quantity,
        'unit_cost' => '50000.00',
        'cogs_amount' => '0.00',
    ]);

    $cable = $orderLine('Kabel jaringan Cat6', '10.00', '100000.00');
    $connector = $orderLine('Konektor RJ45', '5.00', '50000.00');
    $first = $delivery();
    $deliveredCable = $deliver($first, $cable, '4.00');
    $deliveredConnector = $deliver($first, $connector, '5.00');
    $second = $delivery();
    $deliver($second, $cable, '6.00');

    return [
        'order' => $order,
        'cable' => $cable,
        'connector' => $connector,
        'delivery' => $first,
        'secondDelivery' => $second,
        'deliveredCable' => $deliveredCable,
        'deliveredConnector' => $deliveredConnector,
    ];
}

/**
 * Faktur draf surat jalan pertama, lewat endpoint create-invoice.
 *
 * @param  array{order: SalesOrder, delivery: DeliveryOrder}  $source
 */
function sourceLinkDraft(array $source): CustomerInvoice
{
    $id = postJson("/api/sales-orders/{$source['order']->ulid}/create-invoice", [
        'delivery_order_id' => $source['delivery']->ulid,
    ])->assertCreated()->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

/**
 * Payload form edit faktur: header dan baris dari GET detail, dengan tautan sebagai string (kosong bila tidak ada).
 *
 * @return array<string, mixed>
 */
function sourceLinkFormPayload(CustomerInvoice $invoice): array
{
    $data = getJson("/api/customer-invoices/{$invoice->ulid}")->assertOk()->json('data');

    return [
        ...Arr::only($data, ['invoice_date', 'due_date', 'payment_terms', 'currency', 'status', 'notes']),
        'customer_id' => $data['customer']['id'],
        'branch_id' => $data['branch']['id'],
        'fiscal_year_id' => $data['fiscal_year']['id'],
        'items' => array_map(fn (array $item): array => [
            ...Arr::only($item, [
                'account_id', 'description', 'quantity', 'unit_price', 'discount_percent', 'tax_percent', 'notes',
            ]),
            'sales_order_item_id' => (string) ($item['sales_order_item_id'] ?? ''),
            'delivery_order_item_id' => (string) ($item['delivery_order_item_id'] ?? ''),
        ], $data['items']),
    ];
}

/**
 * Tautan tersimpan per keterangan baris: [baris pesanan, baris surat jalan].
 *
 * @return array<string, array{0: int|null, 1: int|null}>
 */
function sourceLinkStored(CustomerInvoice $invoice): array
{
    return $invoice->items()->orderBy('id')->get()
        ->mapWithKeys(fn (CustomerInvoiceItem $line): array => [
            $line->description => [$line->sales_order_item_id, $line->delivery_order_item_id],
        ])
        ->all();
}

/**
 * Penagihan yang tercatat di pesanan.
 *
 * @param  array{order: SalesOrder, cable: SalesOrderItem, connector: SalesOrderItem}  $source
 * @return array{cable: string, connector: string, amount: string, status: string}
 */
function sourceLinkBilling(array $source): array
{
    $order = $source['order']->refresh();

    return [
        'cable' => (string) $source['cable']->refresh()->billed_quantity,
        'connector' => (string) $source['connector']->refresh()->billed_quantity,
        'amount' => (string) $order->billed_amount,
        'status' => $order->status,
    ];
}

/**
 * Kuantitas baris faktur per keterangan.
 *
 * @return array<string, string>
 */
function sourceLinkQuantities(CustomerInvoice $invoice): array
{
    return $invoice->items()->orderBy('id')->get()
        ->mapWithKeys(fn (CustomerInvoiceItem $line): array => [$line->description => (string) $line->quantity])
        ->all();
}

test('menyunting catatan, kuantitas, dan keterangan lewat form mempertahankan tautan pesanan dan surat jalan', function (string $status) {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['status'] = $status;
    $payload['notes'] = 'Kirim ke bagian keuangan';
    $payload['items'][0]['description'] = 'Kabel jaringan Cat6 biru';
    $payload['items'][0]['quantity'] = 3;
    $payload['items'][0]['notes'] = 'Satu rol menyusul';

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.items.0.sales_order_item_id', $source['cable']->id)
        ->assertJsonPath('data.items.0.delivery_order_item_id', $source['deliveredCable']->id);

    expect(sourceLinkStored($invoice))->toBe([
        'Kabel jaringan Cat6 biru' => [$source['cable']->id, $source['deliveredCable']->id],
        'Konektor RJ45' => [$source['connector']->id, $source['deliveredConnector']->id],
    ])
        ->and($invoice->refresh()->notes)->toBe('Kirim ke bagian keuangan')
        ->and((string) $invoice->grand_total)->toBe('550000.00')
        ->and((string) $source['cable']->refresh()->billed_quantity)->toBe('3.00')
        ->and((string) $source['connector']->refresh()->billed_quantity)->toBe('5.00');
})->with(['disimpan sebagai draf' => 'draft', 'langsung dikirim' => 'sent']);

test('surat jalan yang sudah ditagih tetap tidak bisa ditagih lagi setelah drafnya disunting', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0]['notes'] = 'Satu rol menyusul';
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

    postJson("/api/sales-orders/{$source['order']->ulid}/create-invoice", [
        'delivery_order_id' => $source['delivery']->ulid,
    ])->assertUnprocessable()->assertJsonValidationErrors('items');

    expect((string) $source['cable']->refresh()->billed_quantity)->toBe('4.00')
        ->and(CustomerInvoice::query()->where('sales_order_id', $source['order']->id)->count())->toBe(1);
});

test('baris yang dihapus benar-benar hilang dan baris manual baru tidak mewarisi tautannya', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'] = [
        [
            'account_id' => $this->revenue->id,
            'description' => 'Ongkos kirim',
            'quantity' => 1,
            'unit_price' => 50000,
            'sales_order_item_id' => '',
            'delivery_order_item_id' => '',
        ],
        $payload['items'][1],
    ];
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

    expect(sourceLinkStored($invoice))->toBe([
        'Ongkos kirim' => [null, null],
        'Konektor RJ45' => [$source['connector']->id, $source['deliveredConnector']->id],
    ]);
});

test('klien yang hanya mengirim id baris tetap mempertahankan tautan', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $connectorLine = $invoice->items()->where('sales_order_item_id', $source['connector']->id)->sole();

    putJson("/api/customer-invoices/{$invoice->ulid}", ['items' => [
        [
            'account_id' => $this->revenue->id,
            'description' => 'Ongkos kirim',
            'quantity' => 1,
            'unit_price' => 50000,
        ],
        [
            'id' => $connectorLine->id,
            'account_id' => $this->revenue->id,
            'description' => 'Konektor RJ45',
            'quantity' => 5,
            'unit_price' => 50000,
        ],
    ]])->assertOk();

    expect(sourceLinkStored($invoice))->toBe([
        'Ongkos kirim' => [null, null],
        'Konektor RJ45' => [$source['connector']->id, $source['deliveredConnector']->id],
    ]);
});

test('tautan yang tidak tersimpan di faktur ini ditolak 422 tanpa mengubah baris', function (Closure $forge, string $field) {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $other = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $otherInvoice = sourceLinkDraft($other);
    $lineIds = $invoice->items()->pluck('id')->all();

    $payload = sourceLinkFormPayload($invoice);
    $line = Arr::except($payload['items'][0], ['sales_order_item_id', 'delivery_order_item_id']);
    $payload['items'][0] = [...$line, ...$forge($source, $other, $otherInvoice)];

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["items.0.{$field}" => __('customer_invoices.line_source_mismatch')]);

    expect($invoice->items()->pluck('id')->all())->toBe($lineIds);
})->with([
    'baris pesanan lain' => [
        fn (array $own, array $other): array => [
            'sales_order_item_id' => $other['cable']->id,
            'delivery_order_item_id' => $other['deliveredCable']->id,
        ],
        'sales_order_item_id',
    ],
    'baris surat jalan dari pesanan lain' => [
        fn (array $own, array $other): array => [
            'sales_order_item_id' => $own['cable']->id,
            'delivery_order_item_id' => $other['deliveredCable']->id,
        ],
        'delivery_order_item_id',
    ],
    'baris surat jalan milik baris pesanan yang berbeda' => [
        fn (array $own): array => [
            'sales_order_item_id' => $own['cable']->id,
            'delivery_order_item_id' => $own['deliveredConnector']->id,
        ],
        'delivery_order_item_id',
    ],
    'tautan surat jalan dibuang diam-diam' => [
        fn (array $own): array => ['sales_order_item_id' => $own['cable']->id],
        'delivery_order_item_id',
    ],
    'id yang tidak ada' => [
        fn (): array => ['sales_order_item_id' => 999999999, 'delivery_order_item_id' => 999999999],
        'sales_order_item_id',
    ],
    'id baris faktur lain' => [
        fn (array $own, array $other, CustomerInvoice $otherInvoice): array => ['id' => $otherInvoice->items()->value('id')],
        'id',
    ],
]);

test('tautan milik perusahaan lain ditolak 403 tanpa mengubah baris', function (string $field, string $foreignKey) {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $foreign = sourceLinkDeliveredOrder($foreignBranch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $lineIds = $invoice->items()->pluck('id')->all();

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0][$field] = $foreign[$foreignKey]->id;

    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect($invoice->items()->pluck('id')->all())->toBe($lineIds);
})->with([
    'baris pesanan' => ['sales_order_item_id', 'cable'],
    'baris surat jalan' => ['delivery_order_item_id', 'deliveredCable'],
]);

test('faktur manual baru tidak bisa menautkan diri ke pesanan', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);

    $id = postJson('/api/customer-invoices', [
        'customer_id' => $source['order']->customer_id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'invoice_date' => '2026-03-15',
        'due_date' => '2026-04-14',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [[
            'account_id' => $this->revenue->id,
            'description' => 'Jasa instalasi',
            'quantity' => 1,
            'unit_price' => 750000,
            'sales_order_item_id' => $source['cable']->id,
            'delivery_order_item_id' => $source['deliveredCable']->id,
        ]],
    ])->assertCreated()->json('data.id');

    expect(sourceLinkStored(CustomerInvoice::query()->findOrFail($id)))->toBe(['Jasa instalasi' => [null, null]]);
});

test('menghapus faktur draf mengembalikan kuantitas, nilai, dan status pesanan sehingga bisa ditagih lagi', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $billed = ['cable' => '4.00', 'connector' => '5.00', 'amount' => '650000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED];

    expect(sourceLinkBilling($source))->toBe($billed);

    deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertNoContent();

    expect(sourceLinkBilling($source))->toBe([
        'cable' => '0.00', 'connector' => '0.00', 'amount' => '0.00', 'status' => SalesOrder::STATUS_DELIVERED,
    ]);

    // Permintaan hapus yang terulang tidak mengurangi dua kali.
    $replacement = sourceLinkDraft($source);
    deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertNotFound();

    expect(sourceLinkQuantities($replacement))->toBe(['Kabel jaringan Cat6' => '4.00', 'Konektor RJ45' => '5.00'])
        ->and(sourceLinkBilling($source))->toBe($billed);
});

test('menghapus satu dari dua draf hanya melepas bagiannya dan membuka lagi pesanan yang sudah selesai', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $first = sourceLinkDraft($source);
    $second = sourceLinkDraft([...$source, 'delivery' => $source['secondDelivery']]);
    $completed = ['cable' => '10.00', 'connector' => '5.00', 'amount' => '1250000.00', 'status' => SalesOrder::STATUS_COMPLETED];

    expect(sourceLinkBilling($source))->toBe($completed);

    deleteJson("/api/customer-invoices/{$first->ulid}")->assertNoContent();

    expect(sourceLinkBilling($source))->toBe([
        'cable' => '6.00', 'connector' => '0.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
    ])->and(sourceLinkQuantities($second))->toBe(['Kabel jaringan Cat6' => '6.00']);

    sourceLinkDraft($source);

    expect(sourceLinkBilling($source))->toBe($completed);
});

test('membuang baris tertaut dari draf mengembalikan kuantitas baris itu saja', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'] = [$payload['items'][1]];
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

    expect(sourceLinkBilling($source))->toBe([
        'cable' => '0.00', 'connector' => '5.00', 'amount' => '250000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
    ])->and(sourceLinkQuantities(sourceLinkDraft($source)))->toBe(['Kabel jaringan Cat6' => '4.00']);
});

test('menurunkan kuantitas baris tertaut melepas selisihnya untuk faktur berikutnya', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0]['quantity'] = 3;

    // Menyimpan ulang nilai yang sama tidak mengurangi lagi.
    foreach (range(1, 2) as $attempt) {
        putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

        expect(sourceLinkBilling($source))->toBe([
            'cable' => '3.00', 'connector' => '5.00', 'amount' => '550000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
        ]);
    }

    expect(sourceLinkQuantities(sourceLinkDraft($source)))->toBe(['Kabel jaringan Cat6' => '1.00'])
        ->and(sourceLinkBilling($source)['cable'])->toBe('4.00');
});

test('menaikkan kuantitas baris tertaut ikut tercatat sampai batas yang sudah terkirim', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0]['quantity'] = 6;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();

    $raised = ['cable' => '6.00', 'connector' => '5.00', 'amount' => '850000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED];
    expect(sourceLinkBilling($source))->toBe($raised);

    // Surat jalan kedua membawa 6 kabel, tetapi 2 di antaranya sudah ikut faktur pertama.
    $second = sourceLinkDraft([...$source, 'delivery' => $source['secondDelivery']]);
    expect(sourceLinkQuantities($second))->toBe(['Kabel jaringan Cat6' => '4.00']);

    $payload['items'][0]['quantity'] = 6.5;
    $payload['notes'] = 'Tidak boleh tersimpan';
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('customer_invoices.line_quantity_exceeds_billable', [
            'item' => 'Kabel jaringan Cat6', 'max' => '6.00',
        ])]);

    expect(sourceLinkQuantities($invoice))->toBe(['Kabel jaringan Cat6' => '6.00', 'Konektor RJ45' => '5.00'])
        ->and($invoice->refresh()->notes)->toBeNull()
        ->and(sourceLinkBilling($source)['cable'])->toBe('10.00');
});

test('menggandakan baris tertaut tidak bisa menagih melebihi yang terkirim', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $before = sourceLinkBilling($source);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][] = $payload['items'][1];
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertUnprocessable()->assertJsonValidationErrors('items');

    expect(sourceLinkBilling($source))->toBe($before);
});

test('baris manual, harga, dan catatan tidak menyentuh pesanan', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $before = sourceLinkBilling($source);
    $manualLine = [
        'account_id' => $this->revenue->id,
        'description' => 'Ongkos kirim',
        'quantity' => 2,
        'unit_price' => 50000,
        'sales_order_item_id' => '',
        'delivery_order_item_id' => '',
    ];

    $payload = sourceLinkFormPayload($invoice);
    $payload['notes'] = 'Kirim ke bagian keuangan';
    $payload['items'][0]['unit_price'] = 90000;
    $payload['items'][] = $manualLine;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    expect(sourceLinkBilling($source))->toBe($before);

    $payload['items'][2]['quantity'] = 1;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    expect(sourceLinkBilling($source))->toBe($before);

    // Harga draf sudah berubah, tetapi yang dilepas tetap nilai pesanan yang dulu tercatat.
    deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertNoContent();
    expect(sourceLinkBilling($source))->toBe([
        'cable' => '0.00', 'connector' => '0.00', 'amount' => '0.00', 'status' => SalesOrder::STATUS_DELIVERED,
    ]);
});

test('membatalkan faktur draf melepas kuantitasnya satu kali saja', function (string $status) {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $billed = sourceLinkBilling($source);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $status])->assertOk();
    expect(sourceLinkBilling($source))->toBe([
        'cable' => '0.00', 'connector' => '0.00', 'amount' => '0.00', 'status' => SalesOrder::STATUS_DELIVERED,
    ]);

    $replacement = sourceLinkDraft($source);
    expect(sourceLinkQuantities($replacement))->toBe(['Kabel jaringan Cat6' => '4.00', 'Konektor RJ45' => '5.00']);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0]['quantity'] = 1;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    expect(sourceLinkBilling($source))->toBe($billed);
})->with(['cancelled', 'void']);

test('faktur yang sudah dijurnal tidak mengubah penagihan pesanan selama tidak dibatalkan', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    $billed = sourceLinkBilling($source);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    expect($invoice->refresh()->journal_entry_id)->not->toBeNull()
        ->and(sourceLinkBilling($source))->toBe($billed);

    $payload = sourceLinkFormPayload($invoice);
    $payload['items'][0]['description'] = 'Kabel jaringan Cat6 biru';
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertOk();
    expect(sourceLinkBilling($source))->toBe($billed);

    $payload['items'][0]['quantity'] = 3;
    putJson("/api/customer-invoices/{$invoice->ulid}", $payload)->assertUnprocessable();
    deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertUnprocessable();
    expect(sourceLinkBilling($source))->toBe($billed);

});

test('membatalkan faktur yang sudah dijurnal membalik jurnalnya dan membuka lagi kuantitasnya satu kali saja', function (string $status) {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $invoice = sourceLinkDraft($source);
    sourceLinkDraft([...$source, 'delivery' => $source['secondDelivery']]);
    $completed = ['cable' => '10.00', 'connector' => '5.00', 'amount' => '1250000.00', 'status' => SalesOrder::STATUS_COMPLETED];

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    expect(sourceLinkBilling($source))->toBe($completed);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $status])->assertOk();
    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $status])->assertUnprocessable();

    // Dua jurnal: posting awal dan satu pembalik, walau pembatalan diminta dua kali.
    expect(JournalEntry::query()->where('source_type', CustomerInvoice::class)->where('source_id', $invoice->id)->count())->toBe(2)
        ->and(sourceLinkBilling($source))->toBe([
            'cable' => '6.00', 'connector' => '0.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
        ])
        ->and(sourceLinkQuantities(sourceLinkDraft($source)))->toBe(['Kabel jaringan Cat6' => '4.00', 'Konektor RJ45' => '5.00'])
        ->and(sourceLinkBilling($source))->toBe($completed);
})->with(['cancelled', 'void']);

test('faktur yang terkirim di tengah permintaan hapus tidak ikut terhapus', function () {
    $source = sourceLinkDeliveredOrder($this->branch, $this->fiscalYear, $this->revenue);
    $staleDraft = sourceLinkDraft($source);
    $billed = sourceLinkBilling($source);

    putJson("/api/customer-invoices/{$staleDraft->ulid}", ['status' => 'sent'])->assertOk();

    expect($staleDraft->status)->toBe('draft')
        ->and(fn () => app(DeleteDraftCustomerInvoiceAction::class)->execute($staleDraft))->toThrow(ValidationException::class)
        ->and(CustomerInvoice::query()->whereKey($staleDraft->id)->value('status'))->toBe('sent')
        ->and(sourceLinkBilling($source))->toBe($billed);
});

test('menghapus draf jasa mengembalikan pesanan ke status dikonfirmasi', function () {
    $order = SalesOrder::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $this->branch->id])->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
        'subtotal' => '1500000.00',
        'grand_total' => '1500000.00',
    ]);
    $service = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->service()->create(['branch_id' => $this->branch->id])->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_SERVICE,
        'account_id' => $this->revenue->id,
        'description' => 'Jasa instalasi',
        'quantity' => '2.00',
        'unit_price' => '750000.00',
        'line_total' => '1500000.00',
    ]);
    $bill = fn (): string => CustomerInvoice::query()->findOrFail(
        postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertCreated()->json('data.id'),
    )->ulid;

    $ulid = $bill();
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_COMPLETED);

    deleteJson("/api/customer-invoices/{$ulid}")->assertNoContent();

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED)
        ->and((string) $order->billed_amount)->toBe('0.00')
        ->and((string) $service->refresh()->billed_quantity)->toBe('0.00');

    $bill();
    expect((string) $service->refresh()->billed_quantity)->toBe('2.00')
        ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_COMPLETED);
});

test('pembulatan PPN faktur parsial tidak menyisakan nilai tertagih setelah draf dihapus', function () {
    $taxGroup = TaxGroup::factory()->create(['is_active' => true]);
    TaxRule::factory()->create([
        'tax_group_id' => $taxGroup->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'effective_from' => '2025-01-01',
    ]);
    $order = SalesOrder::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $this->branch->id])->id,
        'status' => SalesOrder::STATUS_PARTIALLY_DELIVERED,
        'subtotal' => '99999.99',
        'tax_amount' => '11000.00',
        'grand_total' => '110999.99',
    ]);
    $line = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->finishedGood()->create(['branch_id' => $this->branch->id])->id,
        'account_id' => $this->revenue->id,
        'quantity' => '3.00',
        'delivered_quantity' => '1.00',
        'unit_price' => '33333.33',
        'tax_group_id' => $taxGroup->id,
        'tax_percent' => '11.0000',
        'tax_amount' => '11000.00',
        'line_total' => '110999.99',
    ]);
    $bill = fn (): CustomerInvoice => CustomerInvoice::query()->findOrFail(
        postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertCreated()->json('data.id'),
    );

    // Sepertiga nilai pesanan adalah 36.999,99; faktur membulatkan PPN-nya sendiri menjadi 37.000,00.
    $partial = $bill();
    expect((string) $partial->grand_total)->toBe('37000.00');

    deleteJson("/api/customer-invoices/{$partial->ulid}")->assertNoContent();
    expect((string) $order->refresh()->billed_amount)->toBe('0.00')
        ->and($order->status)->toBe(SalesOrder::STATUS_PARTIALLY_DELIVERED);

    $line->update(['delivered_quantity' => '3.00']);
    expect((string) $bill()->grand_total)->toBe('110999.99')
        ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_COMPLETED);
});
