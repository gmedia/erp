<?php

use App\Models\Account;
use App\Models\ApPayment;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ap-payments');

/**
 * @param  array<string>  $permissions
 */
function makeApPaymentScopeUser(?int $branchId, array $permissions = []): User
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
    foreach (array_merge(['ap_payment', 'ap_payment.edit', 'ap_payment.delete'], $permissions) as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

function makeApPaymentForBranch(Branch $branch, array $overrides = []): ApPayment
{
    return ApPayment::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'supplier_id' => Supplier::factory()->create()->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'status' => 'draft',
        'payment_number' => 'PAY-' . fake()->unique()->numerify('######'),
        'confirmed_by' => null,
        'confirmed_at' => null,
    ], $overrides));
}

describe('AP Payment branch isolation', function () {
    test('branch-scoped user lists only own branch even when requesting another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownPayment = makeApPaymentForBranch($branchA);
        $otherPayment = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        $ids = collect(getJson('/api/ap-payments?branch_id=' . $branchB->id)->assertOk()->json('data'))
            ->pluck('id');

        expect($ids)->toContain($ownPayment->id)
            ->and($ids)->not->toContain($otherPayment->id);
    });

    test('branch-scoped user gets 404 when showing a payment from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPayment = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        getJson('/api/ap-payments/' . $otherPayment->id)->assertNotFound();
    });

    test('branch-scoped user can show a payment from own branch', function () {
        $branchA = Branch::factory()->create();
        $ownPayment = makeApPaymentForBranch($branchA);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        getJson('/api/ap-payments/' . $ownPayment->id)->assertOk();
    });

    test('branch-scoped user gets 404 when updating a payment from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPayment = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        putJson('/api/ap-payments/' . $otherPayment->id, [
            'notes' => 'Diubah lintas cabang',
        ])->assertNotFound();

        expect($otherPayment->fresh()->notes)->not->toBe('Diubah lintas cabang');
    });

    test('branch-scoped user cannot move own payment to another branch on update', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownPayment = makeApPaymentForBranch($branchA);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        putJson('/api/ap-payments/' . $ownPayment->id, [
            'branch_id' => $branchB->id,
        ]);

        expect($ownPayment->fresh()->branch_id)->toBe($branchA->id);
    });

    test('branch-scoped user gets 404 when deleting a payment from another branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPayment = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        deleteJson('/api/ap-payments/' . $otherPayment->id)->assertNotFound();

        expect(ApPayment::query()->whereKey($otherPayment->id)->exists())->toBeTrue();
    });

    test('branch-scoped user store is forced to own branch', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::factory()->create();
        $bankAccount = Account::factory()->create(['type' => 'asset']);
        $supplierBill = SupplierBill::factory()->confirmed()->create(['supplier_id' => $supplier->id]);
        $allocationAmount = (int) $supplierBill->grand_total;

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id, ['ap_payment.create']), ['*']);

        postJson('/api/ap-payments', [
            'supplier_id' => $supplier->id,
            'branch_id' => $branchB->id,
            'fiscal_year_id' => $fiscalYear->id,
            'payment_date' => '2026-03-05',
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $bankAccount->id,
            'currency' => 'IDR',
            'total_amount' => $allocationAmount,
            'status' => 'draft',
            'allocations' => [
                ['supplier_bill_id' => $supplierBill->id, 'allocated_amount' => $allocationAmount],
            ],
        ])->assertCreated();

        expect(ApPayment::query()->latest('id')->first()->branch_id)->toBe($branchA->id);
    });

    test('branch-scoped export contains only own branch rows', function () {
        Excel::fake();
        Storage::fake('public');

        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownPayment = makeApPaymentForBranch($branchA);
        makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser($branchA->id), ['*']);

        // Requesting branch B must still export only branch A rows.
        $response = postJson('/api/ap-payments/export', ['branch_id' => $branchB->id])->assertOk();

        Excel::assertStored('exports/' . $response->json('filename'), 'public', function ($export) use ($ownPayment) {
            return $export->query()->pluck('id')->all() === [$ownPayment->id];
        });
    });

    test('view_all_branches user sees both branches and can filter by branch_id', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $paymentA = makeApPaymentForBranch($branchA);
        $paymentB = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser(null, ['view_all_branches']), ['*']);

        $all = collect(getJson('/api/ap-payments')->assertOk()->json('data'))->pluck('id');
        expect($all)->toContain($paymentA->id, $paymentB->id);

        $filtered = collect(
            getJson('/api/ap-payments?branch_id=' . $branchB->id)->assertOk()->json('data')
        )->pluck('id');
        expect($filtered)->toContain($paymentB->id)
            ->and($filtered)->not->toContain($paymentA->id);
    });

    test('view_all_branches user can show a payment from any branch', function () {
        $branchB = Branch::factory()->create();
        $paymentB = makeApPaymentForBranch($branchB);

        Sanctum::actingAs(makeApPaymentScopeUser(null, ['view_all_branches']), ['*']);

        getJson('/api/ap-payments/' . $paymentB->id)->assertOk();
    });
});
