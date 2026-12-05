<?php

use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ar-receipts');

/**
 * @param  array<string>  $permissions
 */
function makeArReceiptScopeUser(?int $branchId, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branchId,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    foreach (array_merge(['ar_receipt', 'ar_receipt.edit', 'ar_receipt.delete'], $permissions) as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

function makeArReceiptForBranch(Branch $branch, array $overrides = []): ArReceipt
{
    $fiscalYear = FiscalYear::factory()->create([
        'status' => 'open',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);

    return ArReceipt::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create()->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'draft',
        'receipt_number' => 'RCV-' . fake()->unique()->numerify('######'),
        'confirmed_by' => null,
        'confirmed_at' => null,
    ], $overrides));
}

describe('AR Receipt branch isolation', function () {
    test('branch-scoped user lists only own branch even when requesting another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownReceipt = makeArReceiptForBranch($branchA);
        $otherReceipt = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        $response = getJson('/api/ar-receipts?branch_id=' . $branchB->id)->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        expect($ids)->toContain($ownReceipt->id)
            ->and($ids)->not->toContain($otherReceipt->id);
    });

    test('branch-scoped user gets 404 when showing a receipt from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherReceipt = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        getJson('/api/ar-receipts/' . $otherReceipt->id)->assertNotFound();
    });

    test('branch-scoped user can show a receipt from own branch', function () {
        $branchA = Branch::factory()->create();
        $ownReceipt = makeArReceiptForBranch($branchA);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        getJson('/api/ar-receipts/' . $ownReceipt->id)->assertOk();
    });

    test('branch-scoped user gets 404 when updating a receipt from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherReceipt = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        putJson('/api/ar-receipts/' . $otherReceipt->id, [
            'notes' => 'Diubah lintas cabang',
        ])->assertNotFound();

        expect($otherReceipt->fresh()->notes)->not->toBe('Diubah lintas cabang');
    });

    test('branch-scoped user cannot move own receipt to another branch on update', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownReceipt = makeArReceiptForBranch($branchA);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        putJson('/api/ar-receipts/' . $ownReceipt->id, [
            'branch_id' => $branchB->id,
        ]);

        expect($ownReceipt->fresh()->branch_id)->toBe($branchA->id);
    });

    test('branch-scoped user gets 404 when deleting a receipt from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherReceipt = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        deleteJson('/api/ar-receipts/' . $otherReceipt->id)->assertNotFound();

        expect(ArReceipt::query()->whereKey($otherReceipt->id)->exists())->toBeTrue();
    });

    test('branch-scoped user store is forced to own branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $customer = Customer::factory()->create();
        $fiscalYear = FiscalYear::factory()->create();
        $bankAccount = Account::factory()->create();
        $invoice = CustomerInvoice::factory()->create([
            'customer_id' => $customer->id,
            'fiscal_year_id' => $fiscalYear->id,
            'grand_total' => 100000,
            'status' => 'sent',
        ]);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id, ['ar_receipt.create']), ['*']);

        postJson('/api/ar-receipts', [
            'customer_id' => $customer->id,
            'branch_id' => $branchB->id,
            'fiscal_year_id' => $fiscalYear->id,
            'receipt_date' => '2026-03-06',
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $bankAccount->id,
            'currency' => 'IDR',
            'total_amount' => 50000,
            'status' => 'draft',
            'allocations' => [
                ['customer_invoice_id' => $invoice->id, 'allocated_amount' => 50000],
            ],
        ])->assertCreated();

        expect(ArReceipt::query()->latest('id')->first()->branch_id)->toBe($branchA->id);
    });

    test('branch-scoped export contains only own branch rows', function () {
        Excel::fake();
        Storage::fake('public');

        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownReceipt = makeArReceiptForBranch($branchA);
        makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser($branchA->id), ['*']);

        // Requesting branch B must still export only branch A rows.
        $response = postJson('/api/ar-receipts/export', ['branch_id' => $branchB->id])->assertOk();

        Excel::assertStored('exports/' . $response->json('filename'), 'public', function ($export) use ($ownReceipt) {
            return $export->query()->pluck('id')->all() === [$ownReceipt->id];
        });
    });

    test('view_all_branches user sees both branches and can filter by branch_id', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $receiptA = makeArReceiptForBranch($branchA);
        $receiptB = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser(null, ['view_all_branches']), ['*']);

        $all = collect(getJson('/api/ar-receipts')->assertOk()->json('data'))->pluck('id');
        expect($all)->toContain($receiptA->id, $receiptB->id);

        $filtered = collect(
            getJson('/api/ar-receipts?branch_id=' . $branchB->id)->assertOk()->json('data')
        )->pluck('id');
        expect($filtered)->toContain($receiptB->id)
            ->and($filtered)->not->toContain($receiptA->id);
    });

    test('view_all_branches user can show a receipt from any branch', function () {
        $branchB = Branch::factory()->create();
        $receiptB = makeArReceiptForBranch($branchB);

        Sanctum::actingAs(makeArReceiptScopeUser(null, ['view_all_branches']), ['*']);

        getJson('/api/ar-receipts/' . $receiptB->id)->assertOk();
    });
});
