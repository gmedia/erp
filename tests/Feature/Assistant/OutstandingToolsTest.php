<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\Assistant\Tools\CustomerOutstandingTool;
use App\Services\Assistant\Tools\SupplierOutstandingTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registry berisi kedua tool outstanding F1. Dibuat per test agar setiap test
 * mandiri (AppServiceProvider sengaja tidak diubah pada issue ini).
 */
function outstandingRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(CustomerOutstandingTool::class));
    $registry->register(app(SupplierOutstandingTool::class));

    return $registry;
}

/**
 * User dengan employee, izin opsional, dan Employment aktif di cabang opsional.
 *
 * @param  list<string>  $permissions
 */
function outstandingUser(array $permissions = [], ?Branch $branch = null, bool $withEmployment = true): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id;
    }

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    if ($withEmployment && $branch !== null) {
        Employment::factory()->withBranch($branch->id)->create([
            'employee_id' => $employee->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    return $user->refresh();
}

/**
 * Buat satu dokumen outstanding (piutang atau utang) untuk tool tertentu.
 * Status, currency, dan amount eksplisit karena factory mengacak status.
 */
function seedOutstandingFor(string $toolName, Branch $branch, string $partnerName, float $due = 1000, string $currency = 'IDR'): void
{
    if ($toolName === 'customer_outstanding') {
        CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['name' => $partnerName])->id,
            'status' => 'sent',
            'currency' => $currency,
            'grand_total' => $due,
            'amount_received' => 0,
            'amount_due' => $due,
            'due_date' => now()->subDays(3)->toDateString(),
        ]);

        return;
    }

    SupplierBill::factory()->create([
        'branch_id' => $branch->id,
        'supplier_id' => Supplier::factory()->create(['name' => $partnerName])->id,
        'status' => 'confirmed',
        'currency' => $currency,
        'grand_total' => $due,
        'amount_paid' => 0,
        'amount_due' => $due,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);
}

/**
 * @return array<string, array{0: string, 1: string}>
 */
function outstandingToolCases(): array
{
    return [
        'customer_outstanding' => ['customer_outstanding', 'ar_outstanding_report'],
        'supplier_outstanding' => ['supplier_outstanding', 'ap_outstanding_report'],
    ];
}

// ---------------------------------------------------------------------------
// Izin & visibilitas
// ---------------------------------------------------------------------------

it('menyembunyikan tool dari toolsForUser dan menolak invoke tanpa izin', function (string $toolName) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([], $branch);
    $registry = outstandingRegistry();

    expect(collect($registry->toolsForUser($user))->pluck('function.name')->all())
        ->not->toContain($toolName);

    $registry->invoke($toolName, $user, []);
})->with(array_map(fn (array $c) => [$c[0]], outstandingToolCases()))
    ->throws(ApiErrorException::class);

it('menampilkan tool di toolsForUser bila izin dimiliki', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([$permission], $branch);

    expect(collect(outstandingRegistry()->toolsForUser($user))->pluck('function.name')->all())
        ->toContain($toolName);
})->with(outstandingToolCases());

it('menolak user tanpa employee dengan 403', function (string $toolName) {
    outstandingRegistry()->invoke($toolName, User::factory()->create(), []);
})->with(array_map(fn (array $c) => [$c[0]], outstandingToolCases()))
    ->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// Cabang
// ---------------------------------------------------------------------------

it('user cabang A hanya melihat data cabang A', function (string $toolName, string $permission) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    seedOutstandingFor($toolName, $branchA, 'Mitra Cabang A', 500);
    seedOutstandingFor($toolName, $branchB, 'Mitra Cabang B', 900);

    $user = outstandingUser([$permission], $branchA);
    $result = outstandingRegistry()->invoke($toolName, $user, []);

    expect(collect($result->data['partners'])->pluck('partner_name')->all())
        ->toBe(['Mitra Cabang A']);
})->with(outstandingToolCases());

it('user cabang A yang mengirim branch_id cabang B ditolak 403', function (string $toolName, string $permission) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    $user = outstandingUser([$permission], $branchA);

    outstandingRegistry()->invoke($toolName, $user, ['branch_id' => $branchB->id]);
})->with(outstandingToolCases())->throws(ApiErrorException::class);

it('view_all_branches tanpa Employment aktif melihat lintas cabang (B3)', function (string $toolName, string $permission) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    seedOutstandingFor($toolName, $branchA, 'Mitra A', 500);
    seedOutstandingFor($toolName, $branchB, 'Mitra B', 700);

    $user = outstandingUser([$permission, 'view_all_branches'], withEmployment: false);
    $names = collect(outstandingRegistry()->invoke($toolName, $user, [])->data['partners'])
        ->pluck('partner_name')
        ->all();

    expect($names)->toContain('Mitra A', 'Mitra B');
})->with(outstandingToolCases());

it('tanpa Employment aktif dan tanpa view_all_branches ditolak 403', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([$permission], $branch, withEmployment: false);

    outstandingRegistry()->invoke($toolName, $user, []);
})->with(outstandingToolCases())->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// Queue worker: tanpa Auth::user()
// ---------------------------------------------------------------------------

it('berjalan di queue worker tanpa sesi autentikasi', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    seedOutstandingFor($toolName, $branch, 'Mitra Queue', 250);

    $user = outstandingUser([$permission], $branch);

    Auth::logout();
    expect(Auth::user())->toBeNull();

    $result = outstandingRegistry()->invoke($toolName, $user, []);

    expect($result->rowCount)->toBe(1)
        ->and(Auth::user())->toBeNull();
})->with(outstandingToolCases());

// ---------------------------------------------------------------------------
// Argumen & proyeksi
// ---------------------------------------------------------------------------

it('menolak argumen asing dengan 422', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([$permission], $branch);

    outstandingRegistry()->invoke($toolName, $user, ['email' => 'a@example.com']);
})->with(outstandingToolCases())->throws(ValidationException::class);

it('menolak limit di luar 1..50 dengan 422', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([$permission], $branch);

    outstandingRegistry()->invoke($toolName, $user, ['limit' => 51]);
})->with(outstandingToolCases())->throws(ValidationException::class);

it('meredaksi search menjadi len dan sha256_8 di log', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    $user = outstandingUser([$permission], $branch);

    $search = 'Budi Santoso';
    $result = outstandingRegistry()->invoke($toolName, $user, ['search' => $search]);

    expect($result->redactedArguments['search'])->toBe([
        'len' => mb_strlen($search),
        'sha256_8' => substr(hash('sha256', $search), 0, 8),
    ]);
})->with(outstandingToolCases());

it('proyeksi hanya memuat kolom allowlist tanpa PII', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    seedOutstandingFor($toolName, $branch, 'Mitra Proyeksi', 1500);

    $user = outstandingUser([$permission], $branch);
    $row = outstandingRegistry()->invoke($toolName, $user, [])->data['partners'][0];

    $countKey = $toolName === 'customer_outstanding' ? 'invoice_count' : 'bill_count';

    expect(array_keys($row))->toEqualCanonicalizing([
        'partner_id',
        'partner_name',
        $countKey,
        'total_outstanding',
        'overdue_amount',
        'currency',
    ])->and($row['total_outstanding'])->toBe('1500.00');
})->with(outstandingToolCases());

it('mata uang campuran dikelompokkan per currency tanpa melempar error', function (string $toolName, string $permission) {
    $branch = Branch::factory()->create();
    seedOutstandingFor($toolName, $branch, 'Mitra Multi Mata Uang', 1000, 'IDR');
    seedOutstandingFor($toolName, $branch, 'Mitra Multi Mata Uang', 200, 'USD');

    $user = outstandingUser([$permission], $branch);
    $partners = outstandingRegistry()->invoke($toolName, $user, [])->data['partners'];

    expect(collect($partners)->pluck('currency')->sort()->values()->all())->toBe(['IDR', 'USD']);
})->with(outstandingToolCases());
