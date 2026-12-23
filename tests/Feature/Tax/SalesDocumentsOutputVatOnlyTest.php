<?php

use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\SubscriptionPlan;
use App\Models\TaxGroup;
use App\Models\Warehouse;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('tax-engine');

/*
 * Regresi #1990: grup bawaan PPN-STD memuat PPN keluaran DAN PPN masukan. Dokumen penjualan hanya boleh memakai
 * PPN keluaran (11%), bukan jumlah keduanya (22%), dan tidak boleh menyentuh akun PPN masukan 11400.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 09:00:00');

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    foreach ([
        ['11200', 'asset', 'debit'],
        ['11300', 'asset', 'debit'],
        ['11400', 'asset', 'debit'],
        ['21300', 'liability', 'credit'],
        ['41000', 'revenue', 'credit'],
        ['41200', 'revenue', 'credit'],
        ['51000', 'expense', 'debit'],
    ] as [$code, $type, $normalBalance]) {
        Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
        ]);
    }

    seed(TaxRuleSeeder::class);
    $this->taxGroup = TaxGroup::query()->where('code', 'PPN-STD')->sole();
    expect($this->taxGroup->taxRules()->pluck('rate_percent', 'tax_type')->all())
        ->toEqual(['ppn_output' => '11.0000', 'ppn_input' => '11.0000']);

    $this->branch = Branch::factory()->create();
    $this->customer = Customer::factory()->active()->create(['branch_id' => $this->branch->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'sales_order', 'sales_order.create', 'sales_order.approve', 'sales_order.edit',
        'delivery_order', 'delivery_order.create', 'delivery_order.dispatch',
        'sales_return', 'sales_return.create', 'sales_return.confirm',
        'customer_invoice', 'customer_invoice.edit',
        'subscription', 'subscription.run_billing',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Pesanan 10 unit x Rp100.000 dengan PPN-STD, dikonfirmasi lalu dikirim penuh lewat API.
 *
 * @return array{order: array<string, mixed>, delivery: array<string, mixed>}
 */
function outputVatDeliveredOrder(Branch $branch, Customer $customer, TaxGroup $taxGroup): array
{
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->finishedGood()->create(['branch_id' => $branch->id, 'status' => 'active']);
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '20.00',
        'quantity_out' => 0,
        'balance_after' => '20.00',
        'unit_cost' => '50000.00',
        'average_cost_after' => '50000.00',
        'moved_at' => '2026-03-01 08:00:00',
    ]);

    $order = postJson('/api/sales-orders', [
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'default_warehouse_id' => $warehouse->id,
        'order_date' => '2026-03-10',
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'unit_id' => $product->unit_id,
            'quantity' => 10,
            'unit_price' => 100000,
            'tax_group_id' => $taxGroup->id,
        ]],
    ])->assertCreated()->json('data');
    $confirmed = postJson("/api/sales-orders/{$order['ulid']}/confirm")->assertOk()->json('data');

    $delivery = postJson('/api/delivery-orders', [
        'sales_order_id' => $order['id'],
        'warehouse_id' => $warehouse->id,
        'delivery_date' => '2026-03-12',
        'items' => [['sales_order_item_id' => $confirmed['items'][0]['id'], 'quantity_delivered' => 10]],
    ])->assertCreated()->json('data');

    return [
        'order' => $confirmed,
        'delivery' => postJson("/api/delivery-orders/{$delivery['ulid']}/dispatch")->assertOk()->json('data'),
    ];
}

/**
 * Saldo jurnal per kode akun (debit dikurangi kredit).
 *
 * @return array<int|string, string>
 */
function outputVatJournalBalances(?JournalEntry $entry): array
{
    expect($entry)->not->toBeNull();

    return $entry->lines()->with('account')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => bcsub((string) $line->debit, (string) $line->credit, 2),
        ])
        ->all();
}

test('faktur dari pesanan penjualan dengan PPN-STD terbit dengan PPN 11% tanpa PPN masukan', function () {
    ['order' => $order] = outputVatDeliveredOrder($this->branch, $this->customer, $this->taxGroup);

    $invoiceId = postJson("/api/sales-orders/{$order['ulid']}/create-invoice")->assertCreated()->json('data.id');
    putJson("/api/customer-invoices/{$invoiceId}", ['status' => 'sent'])->assertOk();

    $invoice = CustomerInvoice::query()->findOrFail($invoiceId);

    expect((string) $invoice->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and($invoice->taxDocumentLines()->pluck('tax_type')->all())->toBe(['ppn_output'])
        ->and(outputVatJournalBalances($invoice->journalEntry))->toEqual([
            '11200' => '1110000.00',
            '41000' => '-1000000.00',
            '21300' => '-110000.00',
        ]);
});

test('faktur langganan dengan PPN-STD sama dengan pratinjau: Rp1.110.000 untuk paket Rp1.000.000', function () {
    $plan = SubscriptionPlan::factory()->monthly()->active()->create([
        'company_id' => $this->branch->company_id,
        'price' => '1000000.00',
        'tax_group_id' => $this->taxGroup->id,
    ]);
    CustomerSubscription::factory()->active()->create([
        'company_id' => $this->branch->company_id,
        'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id,
        'subscription_plan_id' => $plan->id,
        'quantity' => '1.00',
        'unit_price' => '1000000.00',
        'start_date' => '2026-03-01',
        'end_date' => null,
        'next_billing_date' => '2026-03-01',
        'auto_post_invoice' => true,
        'recognize_deferred_revenue' => false,
    ]);

    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '2026-03-15'])->assertOk()
        ->assertJsonPath('data.estimated_total', '1110000.00');
    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2026-03-15'])->assertOk()
        ->assertJsonPath('data.created', 1)
        ->assertJsonPath('data.failed', 0);

    $invoice = CustomerInvoice::query()->sole();

    expect($invoice->status)->toBe('sent')
        ->and((string) $invoice->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and($invoice->taxDocumentLines()->pluck('tax_type')->all())->toBe(['ppn_output'])
        ->and(outputVatJournalBalances($invoice->journalEntry))->toEqual([
            '11200' => '1110000.00',
            '41200' => '-1000000.00',
            '21300' => '-110000.00',
        ]);
});

test('nota kredit retur penjualan dengan PPN-STD membalik PPN 11% tanpa PPN masukan', function () {
    // Retur langsung dari surat jalan (tanpa faktur) supaya kasus ini tidak bergantung pada create-invoice.
    ['delivery' => $delivery] = outputVatDeliveredOrder($this->branch, $this->customer, $this->taxGroup);

    $return = postJson("/api/delivery-orders/{$delivery['ulid']}/sales-returns", [
        'return_date' => '2026-03-14',
        'reason' => 'damaged',
        'items' => [['delivery_order_item_id' => $delivery['items'][0]['id'], 'quantity' => 4]],
    ])->assertCreated()->json('data');
    postJson("/api/sales-returns/{$return['ulid']}/confirm")->assertOk();

    $salesReturn = SalesReturn::query()->where('ulid', $return['ulid'])->sole();
    $creditNote = CreditNote::query()->findOrFail($salesReturn->credit_note_id);

    expect((string) $creditNote->subtotal)->toBe('400000.00')
        ->and((string) $creditNote->tax_amount)->toBe('44000.00')
        ->and((string) $creditNote->grand_total)->toBe('444000.00')
        ->and((string) $salesReturn->tax_amount)->toBe('44000.00')
        ->and((string) $salesReturn->grand_total)->toBe('444000.00')
        ->and($creditNote->taxDocumentLines()->pluck('tax_type')->all())->toBe(['ppn_output'])
        ->and(outputVatJournalBalances(app(PostCreditNoteJournalAction::class)->execute($creditNote)))->toEqual([
            '11200' => '-444000.00',
            '41000' => '400000.00',
            '21300' => '44000.00',
        ]);
});
