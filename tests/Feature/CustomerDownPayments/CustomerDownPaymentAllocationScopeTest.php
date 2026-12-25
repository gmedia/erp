<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function cdpAllBranchesUser(Branch $branch): User
{
    return cdpUser($branch, [...CDP_PERMISSIONS, 'view_all_branches']);
}

test('unauthenticated requests get 401 and each endpoint needs its permission', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');
    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    $allocation = cdpLastAllocation();

    Sanctum::actingAs(cdpUser($this->branch, ['customer_down_payment']));
    getJson("/api/customer-down-payments/{$downPayment->ulid}/eligible-invoices")->assertOk();
    cdpApply($downPayment, $invoice, '1000.00')->assertForbidden();
    cdpReverse($allocation)->assertForbidden();

    Sanctum::actingAs(cdpUser($this->branch, ['customer_invoice']));
    getJson("/api/customer-down-payments/{$downPayment->ulid}/eligible-invoices")->assertForbidden();

    $this->app['auth']->forgetGuards();
    getJson("/api/customer-down-payments/{$downPayment->ulid}/eligible-invoices")->assertUnauthorized();
    cdpApply($downPayment, $invoice, '1000.00')->assertUnauthorized();
    cdpReverse($allocation)->assertUnauthorized();

    expect($allocation->fresh()->status)->toBe('active');
});

test('a down payment of another company answers 403 and of another branch 404', function () {
    $foreign = CustomerDownPayment::factory()->confirmed()->create(['branch_id' => cdpBranch(Company::factory()->create())->id]);
    $otherBranch = CustomerDownPayment::factory()->confirmed()->create(['branch_id' => cdpBranch()->id]);
    $own = cdpInvoice(cdpConfirmed($this->branch), '600000.00');

    foreach ([[$foreign, 403], [$otherBranch, 404]] as [$downPayment, $status]) {
        $allocation = CustomerDownPaymentAllocation::factory()->create(['customer_down_payment_id' => $downPayment->id]);

        getJson("/api/customer-down-payments/{$downPayment->ulid}/eligible-invoices")->assertStatus($status);
        cdpApply($downPayment, $own, '1000.00')->assertStatus($status);
        cdpReverse($allocation)->assertStatus($status);

        expect($allocation->fresh()->status)->toBe('active');
    }
});

test('an invoice of another company in the payload answers 403 and of another branch 404', function () {
    $downPayment = cdpConfirmed($this->branch);
    $foreign = cdpInvoice($downPayment, '600000.00', ['branch_id' => cdpBranch(Company::factory()->create())->id]);
    $otherBranch = cdpInvoice($downPayment, '600000.00', ['branch_id' => cdpBranch()->id]);

    cdpApply($downPayment, $foreign, '1000.00')->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    cdpApply($downPayment, $otherBranch, '1000.00')->assertNotFound();
    expect(CustomerDownPaymentAllocation::query()->exists())->toBeFalse();

    // Sama seperti penerimaan AR: pemegang view_all_branches boleh memakai faktur cabang lain.
    Sanctum::actingAs(cdpAllBranchesUser($this->branch));
    cdpApply($downPayment, $foreign, '1000.00')->assertForbidden();
    cdpApply($downPayment, $otherBranch, '1000.00')->assertCreated();
});

test('an allocation of another down payment in the URL answers 404', function () {
    $downPayment = cdpConfirmed($this->branch);
    $sibling = cdpConfirmed($this->branch);
    cdpApply($sibling, cdpInvoice($sibling, '600000.00'), '1000.00')->assertCreated();
    $allocation = cdpLastAllocation();
    $foreign = CustomerDownPaymentAllocation::factory()->create([
        'customer_down_payment_id' => CustomerDownPayment::factory()->create(['branch_id' => cdpBranch(Company::factory()->create())->id])->id,
    ]);

    foreach ([$allocation->ulid, (string) $allocation->id, $foreign->ulid] as $key) {
        postJson("/api/customer-down-payments/{$downPayment->ulid}/allocations/{$key}/reverse", ['reason' => 'Salah'])->assertNotFound();
    }

    expect($allocation->fresh()->status)->toBe('active')
        ->and($foreign->fresh()->status)->toBe('active');
});

test('eligible invoices are the open invoices of the customer that the user may see, oldest due date first', function () {
    $downPayment = cdpConfirmed($this->branch);
    $late = cdpInvoice($downPayment, '600000.00', ['due_date' => '2026-07-20', 'tax_amount' => '50000.00']);
    $early = cdpInvoice($downPayment, '700000.00', ['due_date' => '2026-06-14', 'status' => 'overdue']);
    $partial = cdpInvoice($downPayment, '800000.00', ['due_date' => '2026-07-10', 'status' => 'partially_paid', 'amount_received' => '300000.00', 'amount_due' => '500000.00']);
    $otherBranch = cdpInvoice($downPayment, '900000.00', ['branch_id' => cdpBranch()->id, 'due_date' => '2026-07-30']);
    cdpInvoice($downPayment, '1.00', ['customer_id' => Customer::factory()->create()->id]);
    cdpInvoice($downPayment, '1.00', ['currency' => 'USD', 'exchange_rate' => '15500']);
    cdpInvoice($downPayment, '1.00', ['branch_id' => cdpBranch(Company::factory()->create())->id]);

    foreach (['draft', 'paid', 'cancelled', 'void'] as $status) {
        cdpInvoice($downPayment, '1.00', ['status' => $status]);
    }

    $url = "/api/customer-down-payments/{$downPayment->ulid}/eligible-invoices";
    $rows = getJson($url)->assertOk()->assertJsonPath('meta.total', 3)->json('data');

    expect(array_column($rows, 'ulid'))->toBe([$early->ulid, $partial->ulid, $late->ulid])
        ->and($rows[1]['amount_due'])->toBe('500000.00')
        ->and($rows[2])->toBe([
            'id' => $late->id,
            'ulid' => $late->ulid,
            'invoice_number' => $late->invoice_number,
            'branch' => ['id' => $this->branch->id, 'name' => $this->branch->name],
            'invoice_date' => '2026-06-11',
            'due_date' => '2026-07-20',
            'status' => 'sent',
            'currency' => 'IDR',
            'grand_total' => '600000.00',
            'tax_amount' => '50000.00',
            'amount_due' => '600000.00',
        ])
        ->and(array_column(getJson("{$url}?per_page=1&page=2")->assertOk()->json('data'), 'ulid'))->toBe([$partial->ulid]);

    getJson("{$url}?per_page=101")->assertUnprocessable();

    Sanctum::actingAs(cdpAllBranchesUser($this->branch));
    expect(array_column(getJson($url)->assertOk()->json('data'), 'ulid'))->toBe([$early->ulid, $partial->ulid, $late->ulid, $otherBranch->ulid]);
});

test('show returns the allocations, the list does not', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');
    cdpApply($downPayment, $invoice, '1000.00', ['notes' => 'Termin pertama'])->assertCreated();
    $first = cdpLastAllocation();
    cdpReverse($first)->assertOk();
    cdpApply($downPayment, $invoice, '2000.00')->assertCreated();
    $first->refresh();

    $rows = getJson("/api/customer-down-payments/{$downPayment->ulid}")->assertOk()->json('data.allocations');

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray([
            'ulid' => $first->ulid,
            'customer_invoice' => ['id' => $invoice->id, 'ulid' => $invoice->ulid, 'invoice_number' => $invoice->invoice_number],
            'application_date' => '2026-06-15',
            'amount' => '1000.00',
            'net_amount' => '1000.00',
            'tax_amount' => '0.00',
            'status' => 'reversed',
            'notes' => 'Termin pertama',
            'journal_entry' => $first->journalEntry->only(['id', 'ulid', 'entry_number']),
            'reversal_date' => '2026-06-15',
            'reversal_reason' => 'Salah pilih faktur',
            'reversal_journal_entry' => $first->reversalJournalEntry->only(['id', 'ulid', 'entry_number']),
        ])
        ->and($rows[1]['status'])->toBe('active')
        ->and($rows[1]['reversal_journal_entry'])->toBeNull()
        ->and(getJson('/api/customer-down-payments')->assertOk()->json('data.0'))->not->toHaveKey('allocations');

    Sanctum::actingAs(cdpUser($this->branch, ['customer_invoice']));
    getJson("/api/customer-invoices/{$invoice->ulid}")->assertOk()->assertJsonPath('data.down_payment_applied', '2000.00');
});

test('an invoice without a company belongs to the default company', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');
    CustomerInvoice::query()->whereKey($invoice->id)->update(['company_id' => null]);

    $isDefault = $downPayment->company_id === CustomerInvoice::defaultCompanyId();
    expect($isDefault)->toBeTrue();

    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
});
