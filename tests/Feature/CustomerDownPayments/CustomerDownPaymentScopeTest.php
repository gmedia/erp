<?php

use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\json;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

const CDP_RECORD_REQUESTS = [
    'show' => ['GET', ''],
    'update' => ['PUT', ''],
    'confirm' => ['POST', '/confirm'],
    'void' => ['POST', '/void'],
    'delete' => ['DELETE', ''],
];

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Pengguna yang boleh melihat semua cabang perusahaannya sendiri. */
function cdpCompanyWideUser(Branch $branch): User
{
    return cdpUser($branch, [...CDP_PERMISSIONS, 'ar_receipt', 'view_all_branches']);
}

test('unauthenticated requests get 401', function () {
    $downPayment = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);

    getJson('/api/customer-down-payments')->assertUnauthorized();
    postJson('/api/customer-down-payments')->assertUnauthorized();

    foreach (CDP_RECORD_REQUESTS as [$method, $suffix]) {
        json($method, "/api/customer-down-payments/{$downPayment->ulid}{$suffix}")->assertUnauthorized();
    }
});

test('records of another company answer 403, like AR receipts', function () {
    $foreignBranch = cdpBranch(Company::factory()->create());
    $foreign = CustomerDownPayment::factory()->create(['branch_id' => $foreignBranch->id]);
    $foreignReceipt = ArReceipt::factory()->create(['branch_id' => $foreignBranch->id]);
    $before = $foreign->fresh()->getAttributes();
    Sanctum::actingAs(cdpCompanyWideUser($this->branch));

    expect($foreign->company_id)->toBe($foreignBranch->company_id);
    getJson("/api/ar-receipts/{$foreignReceipt->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    foreach (CDP_RECORD_REQUESTS as [$method, $suffix]) {
        json($method, "/api/customer-down-payments/{$foreign->ulid}{$suffix}", ['void_reason' => 'Batal', 'notes' => 'Diubah'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($foreign->fresh()->getAttributes())->toBe($before)
        ->and(getJson('/api/customer-down-payments')->assertOk()->json('data'))->toBe([])
        ->and(getJson("/api/customer-down-payments?customer_id={$foreign->customer_id}")->assertOk()->json('data'))->toBe([]);

    getJson("/api/customer-down-payments?branch_id={$foreignBranch->id}")->assertForbidden();
});

test('payload references to another company answer 403 on store and update', function (string $field, Closure $foreignId) {
    $foreignBranch = cdpBranch(Company::factory()->create());
    $own = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);
    $id = $foreignId($foreignBranch);
    Sanctum::actingAs(cdpCompanyWideUser($this->branch));

    postJson('/api/customer-down-payments', cdpPayload($this->branch, [$field => $id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/customer-down-payments/{$own->ulid}", [$field => $id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(CustomerDownPayment::query()->count())->toBe(1);
})->with([
    'customer' => ['customer_id', fn (Branch $branch): int => Customer::factory()->create(['branch_id' => $branch->id])->id],
    'branch' => ['branch_id', fn (Branch $branch): int => $branch->id],
    'tax group' => ['tax_group_id', fn (Branch $branch): int => cdpTaxGroup(company: $branch->company)->id],
    'company' => ['company_id', fn (Branch $branch): int => $branch->company_id],
]);

test('records of another branch answer 404 and stay unchanged', function () {
    $other = CustomerDownPayment::factory()->create(['branch_id' => cdpBranch()->id]);
    $own = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);
    $before = $other->fresh()->getAttributes();
    Sanctum::actingAs(cdpUser($this->branch));

    foreach (CDP_RECORD_REQUESTS as [$method, $suffix]) {
        json($method, "/api/customer-down-payments/{$other->ulid}{$suffix}", ['void_reason' => 'Batal', 'notes' => 'Diubah'])->assertNotFound();
    }

    expect($other->fresh()->getAttributes())->toBe($before)
        ->and(array_column(getJson("/api/customer-down-payments?branch_id={$other->branch_id}")->assertOk()->json('data'), 'id'))->toBe([$own->id]);
});

test('a branch user always stores in the own branch and cannot move a draft', function () {
    $other = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch));

    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch, ['branch_id' => $other->id]))
        ->assertCreated()
        ->assertJsonPath('data.branch.id', $this->branch->id)
        ->json('data.ulid');

    putJson("/api/customer-down-payments/{$ulid}", ['branch_id' => $other->id])
        ->assertOk()
        ->assertJsonPath('data.branch.id', $this->branch->id);
});

test('view_all_branches lists every branch of the company and can filter one', function () {
    $own = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);
    $other = CustomerDownPayment::factory()->create(['branch_id' => cdpBranch()->id]);
    Sanctum::actingAs(cdpCompanyWideUser($this->branch));

    expect(array_column(getJson('/api/customer-down-payments')->assertOk()->json('data'), 'id'))->toEqualCanonicalizing([$own->id, $other->id])
        ->and(array_column(getJson("/api/customer-down-payments?branch_id={$other->branch_id}")->assertOk()->json('data'), 'id'))->toBe([$other->id]);
});

test('a customer with down payments cannot be deleted, exactly like one with receipts', function () {
    $receiptCustomer = ArReceipt::factory()->create(['branch_id' => $this->branch->id])->customer;
    $downPaymentCustomer = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id])->customer;
    Sanctum::actingAs(cdpUser($this->branch, ['customer', 'customer.delete']));

    $expected = deleteJson("/api/customers/{$receiptCustomer->ulid}");
    $actual = deleteJson("/api/customers/{$downPaymentCustomer->ulid}");

    expect($actual->status())->toBe($expected->status())
        ->and($actual->isSuccessful())->toBeFalse()
        ->and($downPaymentCustomer->fresh())->not->toBeNull();
});
