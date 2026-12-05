<?php

use App\Exceptions\ApiErrorException;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Assistant\Tools\AssetLookupTool;
use App\Services\Assistant\Tools\PurchaseOrderStatusTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registri berisi kedua tool F1. Setiap test membangun registri sendiri (mandiri).
 */
function f1ToolRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(AssetLookupTool::class));
    $registry->register(app(PurchaseOrderStatusTool::class));

    return $registry;
}

/**
 * User dengan employee, penempatan aktif di $branch (opsional), dan izin tertentu.
 *
 * @param  list<string>  $permissions
 */
function f1User(array $permissions, ?Branch $branch = null, bool $withEmployee = true): User
{
    $user = User::factory()->create();

    if (! $withEmployee) {
        return $user->refresh();
    }

    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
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

/**
 * Dua cabang A dan B, masing-masing dengan gudang dan aset.
 *
 * @return array{a: Branch, b: Branch, warehouseA: Warehouse, warehouseB: Warehouse}
 */
function f1Fixture(): array
{
    $a = Branch::factory()->create(['name' => 'Cabang Alpha']);
    $b = Branch::factory()->create(['name' => 'Cabang Bravo']);

    $warehouseA = Warehouse::factory()->create(['branch_id' => $a->id, 'name' => 'Gudang Alpha']);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $b->id, 'name' => 'Gudang Bravo']);

    Asset::factory()->create(['branch_id' => $a->id, 'asset_code' => 'AST-A-0001', 'name' => 'Aset Alpha', 'status' => 'active']);
    Asset::factory()->create(['branch_id' => $b->id, 'asset_code' => 'AST-B-0001', 'name' => 'Aset Bravo', 'status' => 'active']);

    PurchaseOrder::factory()->create(['warehouse_id' => $warehouseA->id, 'po_number' => 'PO-A-0001', 'status' => 'confirmed']);
    PurchaseOrder::factory()->create(['warehouse_id' => $warehouseB->id, 'po_number' => 'PO-B-0001', 'status' => 'confirmed']);

    return ['a' => $a, 'b' => $b, 'warehouseA' => $warehouseA, 'warehouseB' => $warehouseB];
}

describe('izin dan daftar tool', function () {
    it('menyembunyikan kedua tool dari user tanpa izin', function () {
        $registry = f1ToolRegistry();
        $user = f1User([], f1Fixture()['a']);

        $names = array_column(array_column($registry->toolsForUser($user), 'function'), 'name');

        expect($names)->not->toContain('asset_lookup')
            ->and($names)->not->toContain('purchase_order_status');
    });

    it('menolak asset_lookup dengan 403 bila izin asset tidak dimiliki', function () {
        $registry = f1ToolRegistry();
        $user = f1User(['purchase_order'], f1Fixture()['a']);

        $registry->invoke('asset_lookup', $user, []);
    })->throws(ApiErrorException::class);

    it('menolak purchase_order_status dengan 403 bila izin purchase_order tidak dimiliki', function () {
        $registry = f1ToolRegistry();
        $user = f1User(['asset'], f1Fixture()['a']);

        $registry->invoke('purchase_order_status', $user, []);
    })->throws(ApiErrorException::class);
});

describe('cakupan cabang strict', function () {
    it('asset_lookup hanya mengembalikan aset cabang user', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset'], $fixture['a']);

        $result = f1ToolRegistry()->invoke('asset_lookup', $user, []);
        $codes = array_column($result->data['assets'], 'asset_code');

        expect($codes)->toBe(['AST-A-0001'])
            ->and($result->rowCount)->toBe(1);
    });

    it('asset_lookup menolak branch_id cabang lain dengan 403', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset'], $fixture['a']);

        f1ToolRegistry()->invoke('asset_lookup', $user, ['branch_id' => $fixture['b']->id]);
    })->throws(ApiErrorException::class);

    it('purchase_order_status hanya mengembalikan PO cabang user', function () {
        $fixture = f1Fixture();
        $user = f1User(['purchase_order'], $fixture['a']);

        $result = f1ToolRegistry()->invoke('purchase_order_status', $user, []);
        $numbers = array_column($result->data['purchase_orders'], 'po_number');

        expect($numbers)->toBe(['PO-A-0001']);
    });

    it('purchase_order_status menolak warehouse_id cabang lain dengan 403', function () {
        $fixture = f1Fixture();
        $user = f1User(['purchase_order'], $fixture['a']);

        f1ToolRegistry()->invoke('purchase_order_status', $user, ['warehouse_id' => $fixture['warehouseB']->id]);
    })->throws(ApiErrorException::class);

    it('purchase_order_status menolak branch_id cabang lain dengan 403', function () {
        $fixture = f1Fixture();
        $user = f1User(['purchase_order'], $fixture['a']);

        f1ToolRegistry()->invoke('purchase_order_status', $user, ['branch_id' => $fixture['b']->id]);
    })->throws(ApiErrorException::class);

    it('menolak user tanpa employee dengan 403', function () {
        f1Fixture();
        $user = f1User(['asset'], null, withEmployee: false);

        f1ToolRegistry()->invoke('asset_lookup', $user, []);
    })->throws(ApiErrorException::class);

    it('menolak user tanpa penempatan aktif tanpa view_all_branches dengan 403', function () {
        f1Fixture();
        $user = f1User(['asset'], null);

        f1ToolRegistry()->invoke('asset_lookup', $user, []);
    })->throws(ApiErrorException::class);

    it('mengizinkan lintas cabang untuk user view_all_branches tanpa penempatan aktif', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset', 'view_all_branches'], null);

        $result = f1ToolRegistry()->invoke('asset_lookup', $user, []);
        $codes = array_column($result->data['assets'], 'asset_code');

        expect($codes)->toContain('AST-A-0001', 'AST-B-0001');
    });
});

describe('queue worker tanpa sesi', function () {
    it('tetap berhasil memanggil tool saat Auth::user() null', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset', 'purchase_order'], $fixture['a']);

        Auth::logout();
        expect(Auth::user())->toBeNull();

        $registry = f1ToolRegistry();

        expect($registry->invoke('asset_lookup', $user, [])->rowCount)->toBe(1)
            ->and($registry->invoke('purchase_order_status', $user, [])->rowCount)->toBe(1);
    });
});

describe('validasi argumen dan proyeksi', function () {
    it('menolak argumen asing dengan 422', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset'], $fixture['a']);

        f1ToolRegistry()->invoke('asset_lookup', $user, ['unknown_field' => 'x']);
    })->throws(ValidationException::class);

    it('membatasi limit ke rentang 1 sampai 50 di dalam tool', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset'], $fixture['a']);

        $result = f1ToolRegistry()->invoke('asset_lookup', $user, ['limit' => 999]);

        expect($result->rowCount)->toBeLessThanOrEqual(50);
    });

    it('mereduksi argumen search menjadi len dan sha256_8 di log', function () {
        $fixture = f1Fixture();
        $user = f1User(['asset'], $fixture['a']);
        $search = 'Aset Alpha';

        $result = f1ToolRegistry()->invoke('asset_lookup', $user, ['search' => $search]);

        expect($result->redactedArguments['search'])->toBe([
            'len' => mb_strlen($search),
            'sha256_8' => substr(hash('sha256', $search), 0, 8),
        ]);
    });

    it('memotong catatan PO di atas 200 karakter', function () {
        $fixture = f1Fixture();
        $user = f1User(['purchase_order'], $fixture['a']);
        PurchaseOrder::query()->where('po_number', 'PO-A-0001')->update(['notes' => str_repeat('c', 350)]);

        $result = f1ToolRegistry()->invoke('purchase_order_status', $user, []);

        expect(mb_strlen($result->data['purchase_orders'][0]['notes']))->toBe(200);
    });
});
