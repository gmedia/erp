<?php

use App\Actions\StockMonitor\IndexStockMonitorAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Assistant\Tools\ApAgingSummaryTool;
use App\Services\Assistant\Tools\ArAgingSummaryTool;
use App\Services\Assistant\Tools\StockOnHandTool;
use App\Services\Assistant\Tools\ToolRegistry;
use App\Services\Assistant\Tools\ToolRequestFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registri berisi tiga tool F1. Dibangun ulang per test (tidak bergantung pada state global).
 */
function f1Registry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(new StockOnHandTool(app(IndexStockMonitorAction::class), new ToolRequestFactory));
    $registry->register(new ArAgingSummaryTool);
    $registry->register(new ApAgingSummaryTool);

    return $registry;
}

/**
 * User dengan employee, izin, dan (opsional) penempatan aktif di cabang tertentu.
 *
 * @param  list<string>  $permissions
 */
function f1User(array $permissions, ?Branch $branch = null, bool $withActiveEmployment = true, bool $withEmployee = true): User
{
    $user = User::factory()->create();

    if (! $withEmployee) {
        return $user->refresh();
    }

    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($withActiveEmployment && $branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }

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

    return $user->refresh();
}

/** Stok aktif (movement terbaru) untuk produk tertentu di gudang tertentu. */
function f1Stock(Warehouse $warehouse, string $productName, float $qty = 12.0): void
{
    $product = Product::factory()->create(['name' => $productName]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'balance_after' => $qty,
        'average_cost_after' => 1000,
    ]);
}

/** Invoice AR outstanding (belum dibayar) pada cabang. */
function f1Invoice(Branch $branch, float $total, string $currency = 'IDR', string $dueDate = '2026-01-10'): void
{
    CustomerInvoice::factory()->create([
        'branch_id' => $branch->id,
        'invoice_date' => '2026-01-01',
        'due_date' => $dueDate,
        'grand_total' => $total,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'amount_due' => $total,
        'status' => 'sent',
        'currency' => $currency,
    ]);
}

/** Bill AP outstanding pada cabang. */
function f1Bill(Branch $branch, float $total, string $currency = 'IDR', string $dueDate = '2026-01-10'): void
{
    SupplierBill::factory()->create([
        'branch_id' => $branch->id,
        'bill_date' => '2026-01-01',
        'due_date' => $dueDate,
        'grand_total' => $total,
        'amount_paid' => 0,
        'amount_due' => $total,
        'status' => 'confirmed',
        'currency' => $currency,
    ]);
}

/** Fixture: dua cabang, masing-masing dengan gudang dan stok serta AR/AP. */
function f1Fixture(): array
{
    $branchA = Branch::factory()->create(['name' => 'Cabang Uji A']);
    $branchB = Branch::factory()->create(['name' => 'Cabang Uji B']);
    $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id]);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);

    f1Stock($warehouseA, 'Produk Cabang A');
    f1Stock($warehouseB, 'Produk Cabang B');
    f1Invoice($branchA, 500000);
    f1Invoice($branchB, 900000);
    f1Bill($branchA, 300000);
    f1Bill($branchB, 700000);

    return [$branchA, $branchB, $warehouseA, $warehouseB];
}

it('hides all three tools from users without permission and rejects invocation with 403', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User([], $branchA);

    $names = array_column(array_column(f1Registry()->toolsForUser($user), 'function'), 'name');

    expect($names)->toBe([]);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, []))
        ->toThrow(ApiErrorException::class);
    expect(fn () => f1Registry()->invoke('ar_aging_summary', $user, []))
        ->toThrow(ApiErrorException::class);
    expect(fn () => f1Registry()->invoke('ap_aging_summary', $user, []))
        ->toThrow(ApiErrorException::class);
});

it('exposes each tool only to users holding its permission', function (): void {
    [$branchA] = f1Fixture();

    $stockUser = f1User(['stock_monitor'], $branchA);
    $agingUser = f1User(['aging_dashboard'], $branchA);

    expect(array_column(array_column(f1Registry()->toolsForUser($stockUser), 'function'), 'name'))
        ->toBe(['stock_on_hand']);
    expect(array_column(array_column(f1Registry()->toolsForUser($agingUser), 'function'), 'name'))
        ->toBe(['ar_aging_summary', 'ap_aging_summary']);
});

it('limits stock_on_hand rows to the user branch and returns only allowlisted fields', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User(['stock_monitor'], $branchA);

    $result = f1Registry()->invoke('stock_on_hand', $user, []);
    $names = array_column($result->data['rows'], 'product_name');

    expect($names)->toContain('Produk Cabang A')
        ->and($names)->not->toContain('Produk Cabang B');

    expect(array_keys($result->data['rows'][0]))->toEqualCanonicalizing([
        'product_code',
        'product_name',
        'warehouse_name',
        'branch_name',
        'quantity_on_hand',
        'unit',
    ]);
});

it('forbids stock_on_hand branch_id of another branch', function (): void {
    [$branchA, $branchB] = f1Fixture();
    $user = f1User(['stock_monitor'], $branchA);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, ['branch_id' => $branchB->id]))
        ->toThrow(ApiErrorException::class);
});

it('forbids stock_on_hand warehouse_id that belongs to another branch', function (): void {
    [$branchA, , , $warehouseB] = f1Fixture();
    $user = f1User(['stock_monitor'], $branchA);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, ['warehouse_id' => $warehouseB->id]))
        ->toThrow(ApiErrorException::class);
});

it('forbids aging summary branch_id of another branch', function (): void {
    [$branchA, $branchB] = f1Fixture();
    $user = f1User(['aging_dashboard'], $branchA);

    expect(fn () => f1Registry()->invoke('ar_aging_summary', $user, ['branch_id' => $branchB->id]))
        ->toThrow(ApiErrorException::class);
    expect(fn () => f1Registry()->invoke('ap_aging_summary', $user, ['branch_id' => $branchB->id]))
        ->toThrow(ApiErrorException::class);
});

it('scopes aging summaries to the user branch', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User(['aging_dashboard'], $branchA);

    $ar = f1Registry()->invoke('ar_aging_summary', $user, [])->data;
    $ap = f1Registry()->invoke('ap_aging_summary', $user, [])->data;

    expect($ar['status'])->toBe('ok')
        ->and($ar['summary']['total_outstanding'])->toBe(500000.0)
        ->and($ap['summary']['total_outstanding'])->toBe(300000.0);
});

it('rejects a user without an employee record with 403', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User([], $branchA, withEmployee: false);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, []))
        ->toThrow(ApiErrorException::class);
});

it('rejects an employee with no active employment and no view_all_branches with 403', function (): void {
    f1Fixture();
    $user = f1User(['stock_monitor', 'aging_dashboard'], null, withActiveEmployment: false);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, []))
        ->toThrow(ApiErrorException::class);
    expect(fn () => f1Registry()->invoke('ar_aging_summary', $user, []))
        ->toThrow(ApiErrorException::class);
});

it('allows cross-branch access with view_all_branches even without an active employment', function (): void {
    [$branchA, $branchB] = f1Fixture();
    $user = f1User(['stock_monitor', 'aging_dashboard', 'view_all_branches'], null, withActiveEmployment: false);

    $stock = f1Registry()->invoke('stock_on_hand', $user, []);
    $names = array_column($stock->data['rows'], 'product_name');

    expect($names)->toContain('Produk Cabang A')
        ->and($names)->toContain('Produk Cabang B');

    $ar = f1Registry()->invoke('ar_aging_summary', $user, ['branch_id' => $branchB->id])->data;

    expect($ar['summary']['total_outstanding'])->toBe(900000.0);
});

it('invokes all tools without an authenticated session (queue worker simulation)', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User(['stock_monitor', 'aging_dashboard'], $branchA);

    Auth::logout();
    expect(Auth::user())->toBeNull();

    $stock = f1Registry()->invoke('stock_on_hand', $user, []);
    $ar = f1Registry()->invoke('ar_aging_summary', $user, []);

    expect($stock->rowCount)->toBeGreaterThan(0)
        ->and($ar->data['status'])->toBe('ok');
});

it('returns a structured mixed_currency payload instead of crashing', function (): void {
    $branchA = Branch::factory()->create();
    f1Invoice($branchA, 100000, 'IDR');
    f1Invoice($branchA, 50, 'USD');
    $user = f1User(['aging_dashboard'], $branchA);

    $result = f1Registry()->invoke('ar_aging_summary', $user, []);

    expect($result->data['status'])->toBe('mixed_currency')
        ->and($result->data['currencies'])->toEqualCanonicalizing(['IDR', 'USD'])
        ->and($result->data)->not->toHaveKey('summary');
});

it('only queries AR for ar_aging_summary and ignores mixed-currency AP bills', function (): void {
    $branchA = Branch::factory()->create();
    f1Invoice($branchA, 500000, 'IDR');
    f1Bill($branchA, 300000, 'IDR');
    f1Bill($branchA, 50, 'USD');
    $user = f1User(['aging_dashboard'], $branchA);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $result = f1Registry()->invoke('ar_aging_summary', $user, [])->data;
    $apQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'supplier_bills')));

    expect($result['status'])->toBe('ok')
        ->and((float) $result['summary']['total_outstanding'])->toBe(500000.0)
        ->and($apQueries)->toBe([]);
});

it('only queries AP for ap_aging_summary and ignores mixed-currency AR invoices', function (): void {
    $branchA = Branch::factory()->create();
    f1Invoice($branchA, 100000, 'IDR');
    f1Invoice($branchA, 50, 'USD');
    f1Bill($branchA, 300000, 'IDR');
    $user = f1User(['aging_dashboard'], $branchA);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $result = f1Registry()->invoke('ap_aging_summary', $user, [])->data;
    $arQueries = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'customer_invoices')));

    expect($result['status'])->toBe('ok')
        ->and((float) $result['summary']['total_outstanding'])->toBe(300000.0)
        ->and($arQueries)->toBe([]);
});

it('rejects arguments outside the schema with 422', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User(['stock_monitor', 'aging_dashboard'], $branchA);

    expect(fn () => f1Registry()->invoke('stock_on_hand', $user, ['unknown_arg' => 'x']))
        ->toThrow(ValidationException::class);
    expect(fn () => f1Registry()->invoke('ar_aging_summary', $user, ['unknown_arg' => 'x']))
        ->toThrow(ValidationException::class);
});

it('redacts the search argument to length and a short hash', function (): void {
    [$branchA] = f1Fixture();
    $user = f1User(['stock_monitor'], $branchA);
    $search = 'Produk Cabang A';

    $result = f1Registry()->invoke('stock_on_hand', $user, ['search' => $search]);

    expect($result->redactedArguments['search'])->toBe([
        'len' => mb_strlen($search),
        'sha256_8' => substr(hash('sha256', $search), 0, 8),
    ]);
});
