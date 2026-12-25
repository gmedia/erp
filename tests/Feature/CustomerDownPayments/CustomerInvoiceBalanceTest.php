<?php

use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('every settlement lowers the invoice balance and drives the payment status', function (array $settlements, string $balance, string $status) {
    $invoice = CustomerInvoice::factory()->sent()->create([
        'due_date' => '2026-07-15',
        'grand_total' => '1000.00',
        'amount_received' => '0.00',
        'amount_due' => '1000.00',
    ]);

    $invoice->updateBalance($settlements);
    $stored = $invoice->fresh();

    expect($stored->balance())->toBe($balance)
        ->and($stored->amount_due)->toBe($balance)
        ->and($stored->status)->toBe($status);
})->with([
    'nothing' => [[], '1000.00', 'sent'],
    'receipt' => [['amount_received' => '100.10'], '899.90', 'partially_paid'],
    'credit note' => [['credit_note_amount' => '100.10'], '899.90', 'partially_paid'],
    'withholding' => [['withholding_tax_amount' => '100.10'], '899.90', 'partially_paid'],
    'down payment' => [['down_payment_applied' => '100.10'], '899.90', 'partially_paid'],
    // Dijumlahkan sebagai float hasilnya 999.9999999999999, jadi faktur ini dulu tidak pernah lunas.
    'all four, to the cent' => [
        ['amount_received' => '700.10', 'credit_note_amount' => '99.80', 'withholding_tax_amount' => '100.05', 'down_payment_applied' => '100.05'],
        '0.00',
        'paid',
    ],
]);

test('a client cannot set down_payment_applied on an invoice', function () {
    $this->seed(CoaSeeder::class);
    $branch = cdpBranch();
    Sanctum::actingAs(cdpUser($branch, ['customer_invoice', 'customer_invoice.create', 'customer_invoice.edit']));
    $payload = [
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_date' => '2026-06-10',
        'due_date' => '2026-07-10',
        'currency' => 'IDR',
        'status' => 'draft',
        'down_payment_applied' => '500000.00',
        'items' => [[
            'account_id' => cdpAccount('41000')->id,
            'description' => 'Jasa instalasi',
            'quantity' => 1,
            'unit_price' => 1000000,
        ]],
    ];

    $ulid = postJson('/api/customer-invoices', $payload)->assertCreated()->json('data.ulid');
    $invoice = CustomerInvoice::query()->where('ulid', $ulid)->sole();
    expect($invoice->down_payment_applied)->toBe('0.00');

    putJson("/api/customer-invoices/{$ulid}", ['status' => 'sent', 'down_payment_applied' => '500000.00'])->assertOk();

    expect($invoice->fresh()->down_payment_applied)->toBe('0.00')
        ->and($invoice->fresh()->amount_due)->toBe('1000000.00');
});
