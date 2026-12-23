<?php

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
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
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
 * Regresi #2006: menyunting faktur draf membuat ulang barisnya. Tautan ke baris pesanan dan surat jalan harus ikut
 * terbawa, karena sisa tagih per surat jalan dihitung dari baris faktur yang menautkannya.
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
        'customer_invoice', 'customer_invoice.create', 'customer_invoice.edit',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Pesanan dua baris (kabel 10 x Rp100.000 dan konektor 5 x Rp50.000) dengan dua surat jalan terkirim: yang pertama
 * membawa 4 kabel dan 5 konektor, yang kedua 6 kabel sisanya.
 *
 * @return array{order: SalesOrder, cable: SalesOrderItem, connector: SalesOrderItem, delivery: DeliveryOrder, deliveredCable: DeliveryOrderItem, deliveredConnector: DeliveryOrderItem}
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
    $deliver($delivery(), $cable, '6.00');

    return [
        'order' => $order,
        'cable' => $cable,
        'connector' => $connector,
        'delivery' => $first,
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
        ->and((string) $source['cable']->refresh()->billed_quantity)->toBe('4.00')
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
