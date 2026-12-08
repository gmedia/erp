<?php

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ManufacturingSummaryTool;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

const MFST_ALL_PERMISSIONS = ['bom', 'production_order', 'mrp_run'];

function mfstRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(ManufacturingSummaryTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function mfstUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id,
        $permissions,
    );

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

/**
 * @return array<string, mixed>
 */
function mfstData(User $user, array $args = []): array
{
    return mfstRegistry()->invoke('manufacturing_summary', $user, $args)->data;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function mfstOrder(Branch $branch, string $status, array $attributes = []): ProductionOrder
{
    return ProductionOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => $status,
        'material_cost' => '0',
        'overhead_cost' => '0',
        'variance_cost' => '0',
        ...$attributes,
    ]);
}

function mfstBom(?Branch $branch, string $status = 'active', bool $active = true): BomVersion
{
    $header = BomHeader::factory()->create([
        'branch_id' => $branch?->id,
        'company_id' => BomHeader::resolveCompanyId($branch?->id),
        'is_active' => $active,
    ]);

    return BomVersion::factory()->create(['bom_header_id' => $header->id, 'status' => $status]);
}

function mfstMrpRun(Branch $branch, Warehouse $warehouse, Product $product, string $shortage): MrpRun
{
    $run = MrpRun::query()->create([
        'run_number' => 'MRP-2026-' . random_int(1000, 9999),
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'horizon_date' => '2026-12-31',
        'status' => MrpRun::STATUS_COMPLETED,
        'total_items_analyzed' => 1,
        'shortage_items_count' => 1,
    ]);

    MrpRunLine::query()->create([
        'mrp_run_id' => $run->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'net_shortage_qty' => $shortage,
        'recommended_action' => MrpRunLine::ACTION_PURCHASE_REQUEST,
    ]);

    return $run;
}

test('manufacturing_summary: menghitung BOM aktif dan perintah produksi per status secara akurat', function () {
    $branch = Branch::factory()->create();
    mfstBom($branch);
    mfstBom($branch);
    mfstBom($branch, 'draft');
    mfstBom($branch, 'active', active: false);
    mfstBom(null);

    mfstOrder($branch, ProductionOrder::STATUS_DRAFT);
    mfstOrder($branch, ProductionOrder::STATUS_RELEASED);
    mfstOrder($branch, ProductionOrder::STATUS_RELEASED);
    mfstOrder($branch, ProductionOrder::STATUS_IN_PROGRESS);
    mfstOrder($branch, ProductionOrder::STATUS_COMPLETED);
    mfstOrder($branch, ProductionOrder::STATUS_CANCELLED);

    $data = mfstData(mfstUser(MFST_ALL_PERMISSIONS, $branch));

    expect($data['boms']['active_count'])->toBe(3)
        ->and($data['production_orders']['by_status'])->toBe([
            'draft' => 1,
            'released' => 2,
            'in_progress' => 1,
            'completed' => 1,
            'cancelled' => 1,
        ])
        ->and($data['production_orders']['open_count'])->toBe(4)
        ->and($data['branch_id'])->toBe($branch->id);
});

test('manufacturing_summary: total biaya BCMath presisi tanpa pembulatan float', function () {
    $branch = Branch::factory()->create();

    mfstOrder($branch, ProductionOrder::STATUS_IN_PROGRESS, ['material_cost' => '1000000.10', 'overhead_cost' => '200000.20', 'variance_cost' => '0.10']);
    mfstOrder($branch, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '2000000.20', 'overhead_cost' => '300000.10', 'variance_cost' => '-0.30']);
    // Draf dan dibatalkan tidak membawa biaya terposting.
    mfstOrder($branch, ProductionOrder::STATUS_DRAFT, ['material_cost' => '999999999.99']);
    mfstOrder($branch, ProductionOrder::STATUS_CANCELLED, ['material_cost' => '888888888.88']);

    $orders = mfstData(mfstUser(['production_order'], $branch))['production_orders'];

    expect($orders['material_cost_total'])->toBe('3000000.30')
        ->and($orders['overhead_cost_total'])->toBe('500000.30')
        ->and($orders['variance_cost_total'])->toBe('-0.20');
});

test('manufacturing_summary: kekurangan MRP terakhir bernilai BCMath dan run lama diabaikan', function () {
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['cost' => '12500.50']);

    mfstMrpRun($branch, $warehouse, $product, '999.0000');
    mfstMrpRun($branch, $warehouse, $product, '3.3333');

    $mrp = mfstData(mfstUser(['mrp_run'], $branch))['mrp'];

    // 3.3333 x 12500.50 = 41667.9166... dipotong BCMath ke 2 desimal (tanpa float).
    expect($mrp['runs_considered'])->toBe(1)
        ->and($mrp['shortage_line_count'])->toBe(1)
        ->and($mrp['total_shortage_value'])->toBe('41667.91');
});

test('manufacturing_summary: tanpa MRP run, kekurangan nol', function () {
    $branch = Branch::factory()->create();

    $mrp = mfstData(mfstUser(['mrp_run'], $branch))['mrp'];

    expect($mrp)->toBe(['runs_considered' => 0, 'shortage_line_count' => 0, 'total_shortage_value' => '0.00']);
});

test('manufacturing_summary: bagian tanpa izin bernilai null (RBAC per bagian)', function () {
    $branch = Branch::factory()->create();
    mfstBom($branch);
    mfstOrder($branch, ProductionOrder::STATUS_DRAFT);

    $data = mfstData(mfstUser(['production_order'], $branch));

    expect($data['production_orders'])->not->toBeNull()
        ->and($data['boms'])->toBeNull()
        ->and($data['mrp'])->toBeNull();
});

test('manufacturing_summary: user tanpa izin manufaktur ditolak 403 dan tool tidak terlihat', function () {
    $branch = Branch::factory()->create();
    $user = mfstUser([], $branch);

    expect(collect(mfstRegistry()->toolsForUser($user))->pluck('function.name')->all())
        ->not->toContain('manufacturing_summary');

    mfstRegistry()->invoke('manufacturing_summary', $user, []);
})->throws(ApiErrorException::class);

test('manufacturing_summary: isolasi cabang ketat dan branch_id lintas cabang ditolak 403', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    mfstOrder($branchA, ProductionOrder::STATUS_IN_PROGRESS, ['material_cost' => '111.00']);
    mfstOrder($branchB, ProductionOrder::STATUS_IN_PROGRESS, ['material_cost' => '222.00']);
    mfstBom($branchA);
    mfstBom($branchB);
    mfstBom($branchB);

    $user = mfstUser(MFST_ALL_PERMISSIONS, $branchA);
    $own = mfstData($user);

    expect($own['production_orders']['material_cost_total'])->toBe('111.00')
        ->and($own['boms']['active_count'])->toBe(1);

    try {
        mfstData($user, ['branch_id' => $branchB->id]);
        test()->fail('Diharapkan 403 untuk cabang lain.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('assistant.branch_forbidden');
    }
});

test('manufacturing_summary: view_all_branches menjumlahkan lintas cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    mfstOrder($branchA, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '111.00']);
    mfstOrder($branchB, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '222.00']);

    $orders = mfstData(mfstUser([...MFST_ALL_PERMISSIONS, 'view_all_branches']))['production_orders'];

    expect($orders['material_cost_total'])->toBe('333.00');
});

test('manufacturing_summary: tanpa PII, output hanya angka agregat', function () {
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $creator = User::factory()->create(['name' => 'Rahasia Penyusun Produksi', 'email' => 'rahasia.penyusun@example.com']);
    $product = Product::factory()->create(['name' => 'Produk Rahasia Pelanggan', 'code' => 'KODE-RAHASIA-77']);

    mfstOrder($branch, ProductionOrder::STATUS_IN_PROGRESS, [
        'order_number' => 'PRD-RAHASIA-0001',
        'created_by' => $creator->id,
        'product_id' => $product->id,
        'notes' => 'Catatan Rahasia Internal',
        'material_cost' => '10.00',
    ]);
    mfstMrpRun($branch, $warehouse, $product, '2');

    $json = (string) json_encode(mfstData(mfstUser(MFST_ALL_PERMISSIONS, $branch)), JSON_UNESCAPED_UNICODE);

    expect($json)
        ->not->toContain('Rahasia')
        ->not->toContain('RAHASIA')
        ->not->toContain('rahasia.penyusun@example.com')
        ->not->toContain('order_number')
        ->not->toContain('created_by')
        ->not->toContain('email');
});

test('manufacturing_summary: skema menolak properti tak dikenal dan branch_id tidak positif', function () {
    $tool = app(ManufacturingSummaryTool::class);

    expect($tool->inputSchema()['additionalProperties'])->toBeFalse()
        ->and($tool->scopeMode())->toBe('branch');

    mfstData(mfstUser(['production_order'], Branch::factory()->create()), ['branch_id' => 0]);
})->throws(ValidationException::class);

test('manufacturing_summary: selector memilih tool lewat kata kunci dan konteks halaman', function () {
    $definitions = [
        ['type' => 'function', 'function' => ['name' => 'manufacturing_summary', 'description' => 'x', 'parameters' => ['type' => 'object']]],
        ['type' => 'function', 'function' => ['name' => 'stock_on_hand', 'description' => 'x', 'parameters' => ['type' => 'object']]],
    ];
    $selector = new ContextualToolSelector;

    $byKeyword = array_column(array_column($selector->select($definitions, 'berapa perintah produksi yang masih berjalan'), 'function'), 'name');
    $byPage = array_column(array_column($selector->select($definitions, 'ringkas', '/manufacturing/mrp'), 'function'), 'name');

    expect($byKeyword)->toContain('manufacturing_summary')
        ->and($byPage)->toContain('manufacturing_summary');
});

test('manufacturing_summary: katalog tautan memuat BOM, perintah produksi, dan MRP sesuai izin', function () {
    $catalog = app(ReportLinkCatalog::class);
    $branch = Branch::factory()->create();
    $user = mfstUser(MFST_ALL_PERMISSIONS, $branch);

    expect($catalog->buildLink($user, 'manufacturing-boms'))->toBe('/manufacturing/boms')
        ->and($catalog->buildLink($user, 'manufacturing-production-orders'))->toBe('/manufacturing/production-orders')
        ->and($catalog->buildLink($user, 'manufacturing-mrp'))->toBe('/manufacturing/mrp')
        ->and($catalog->buildLink(mfstUser([], $branch), 'manufacturing-mrp'))->toBeNull();
});

test('manufacturing_summary: view_all_branches tidak pernah melihat data perusahaan lain', function () {
    $companyA = Company::factory()->create(['is_default' => true]);
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);
    $product = Product::factory()->create(['cost' => '10.00']);

    mfstOrder($branchA, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '111.00']);
    mfstOrder($branchB, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '999.00']);
    mfstBom($branchA);
    mfstBom($branchB);
    mfstMrpRun($branchB, $warehouseB, $product, '5');

    $user = mfstUser([...MFST_ALL_PERMISSIONS, 'view_all_branches'], $branchA);
    $data = mfstData($user);

    expect($data['production_orders']['material_cost_total'])->toBe('111.00')
        ->and($data['boms']['active_count'])->toBe(1)
        ->and($data['mrp']['runs_considered'])->toBe(0);
});

test('manufacturing_summary: branch_id milik perusahaan lain ditolak 403 untuk view_all_branches', function () {
    $companyA = Company::factory()->create(['is_default' => true]);
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $user = mfstUser([...MFST_ALL_PERMISSIONS, 'view_all_branches'], $branchA);

    try {
        mfstData($user, ['branch_id' => $branchB->id]);
        test()->fail('Diharapkan 403 untuk cabang di perusahaan lain.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('company.scope_forbidden');
    }
});

test('manufacturing_summary: pemanggilan berurutan Company A lalu B dalam satu proses tidak saling meracuni', function () {
    $companyA = Company::factory()->create(['is_default' => true]);
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

    mfstOrder($branchA, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '111.00']);
    mfstOrder($branchB, ProductionOrder::STATUS_COMPLETED, ['material_cost' => '999.00']);

    $userA = mfstUser(MFST_ALL_PERMISSIONS, $branchA);
    $userB = mfstUser(MFST_ALL_PERMISSIONS, $branchB);

    // Simulasi singleton `request` yang tercemar perusahaan lain (queue worker / Octane).
    $poisoned = Request::create('/api/poison');
    $poisoned->attributes->set(CompanyScopeResolver::ATTRIBUTE, $companyB->id);
    app()->instance('request', $poisoned);

    $first = mfstData($userA);

    $poisoned->attributes->set(CompanyScopeResolver::ATTRIBUTE, $companyA->id);

    $second = mfstData($userB);
    $third = mfstData($userA);

    expect($first['production_orders']['material_cost_total'])->toBe('111.00')
        ->and($second['production_orders']['material_cost_total'])->toBe('999.00')
        ->and($third['production_orders']['material_cost_total'])->toBe('111.00');
});

test('manufacturing_summary: tool tidak membaca global request()', function () {
    $source = (string) file_get_contents(app_path('Services/Assistant/Tools/ManufacturingSummaryTool.php'));

    expect($source)->not->toContain('request()')
        ->and($source)->not->toContain("app('request')")
        ->and($source)->not->toContain('ATTRIBUTE');
});
