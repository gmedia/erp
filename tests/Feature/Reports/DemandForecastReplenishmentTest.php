<?php

use App\Actions\Reports\CreateDraftReplenishmentFromForecastAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DemandForecastReplenishmentRun;
use App\Models\Department;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqSupplier;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use App\Services\Inventory\DemandForecastService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('demand-forecast-report');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function dfrCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
}

/**
 * @return array{
 *     company: Company,
 *     branch: Branch,
 *     warehouse: Warehouse,
 *     unit: Unit,
 *     category: ProductCategory,
 *     product: Product,
 *     supplierCategory: SupplierCategory,
 *     supplier: Supplier,
 *     department: Department
 * }
 */
function dfrSetup(Company $company, ?Branch $branch = null): array
{
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Gudang Utama',
        'code' => 'WH-DFR-' . $branch->id,
    ]);
    $unit = Unit::factory()->create();
    $category = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'code' => 'DFR-' . $branch->id . '-' . uniqid(),
        'name' => 'Produk Peramalan',
        'unit_id' => $unit->id,
        'product_category_id' => $category->id,
        'branch_id' => $branch->id,
        'cost' => 2500,
        'status' => 'active',
    ]);
    $supplierCategory = SupplierCategory::factory()->create();
    $supplier = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'category_id' => $supplierCategory->id,
        'status' => 'active',
    ]);
    $department = Department::factory()->create();

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'unit' => $unit,
        'category' => $category,
        'product' => $product,
        'supplierCategory' => $supplierCategory,
        'supplier' => $supplier,
        'department' => $department,
    ];
}

/**
 * @param  list<string>  $permissions
 */
function dfrActingUser(Branch $branch, array $permissions): User
{
    $user = CreatesBranchScopedUser::make($branch->id, $permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @param  array<string, mixed>  $setup
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function dfrPayload(array $setup, array $overrides = []): array
{
    return array_merge([
        'target_type' => 'purchase_request',
        'branch_id' => $setup['branch']->id,
        'warehouse_id' => $setup['warehouse']->id,
        'department_id' => $setup['department']->id,
        'needed_by_date' => Carbon::today()->addDays(5)->toDateString(),
        'notes' => 'Generated from demand forecast',
        'idempotency_key' => 'dfr-' . uniqid('', true),
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => '12.50',
            'notes' => 'Forecast line',
            'estimated_unit_price' => '2500',
        ]],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function dfrExecuteAction(array $payload, int $companyId, ?User $actor = null): array
{
    return app(CreateDraftReplenishmentFromForecastAction::class)->execute($payload, $companyId, $actor);
}

function dfrExpectValidationError(callable $callback, string $field): void
{
    $thrown = false;

    try {
        $callback();
    } catch (ValidationException $exception) {
        $thrown = true;
        expect($exception->errors())->toHaveKey($field);
    }

    expect($thrown)->toBeTrue();
}

function dfrExpectScopeForbidden(callable $callback): void
{
    $thrown = false;

    try {
        $callback();
    } catch (ApiErrorException $exception) {
        $thrown = true;
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('company.scope_forbidden');
    }

    expect($thrown)->toBeTrue();
}

/**
 * @param  array<string, mixed>  $setup
 */
function dfrSeedForecast(array $setup): void
{
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    for ($i = 0; $i < 30; $i++) {
        StockMovement::factory()->create([
            'product_id' => $setup['product']->id,
            'warehouse_id' => $setup['warehouse']->id,
            'movement_type' => 'sales',
            'quantity_in' => 0,
            'quantity_out' => '10',
            'balance_after' => 0,
            'moved_at' => $asOf->copy()->subDays($i)->setTime(9, 0)->toDateTimeString(),
            'created_by' => null,
        ]);
    }

    StockMovement::factory()->create([
        'product_id' => $setup['product']->id,
        'warehouse_id' => $setup['warehouse']->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '25',
        'quantity_out' => 0,
        'balance_after' => '25',
        'moved_at' => $asOf->copy()->setTime(12, 0)->toDateTimeString(),
        'created_by' => null,
    ]);

    WarehouseReorderPoint::factory()->create([
        'company_id' => $setup['company']->id,
        'branch_id' => $setup['branch']->id,
        'warehouse_id' => $setup['warehouse']->id,
        'product_id' => $setup['product']->id,
        'min_qty' => 5,
        'max_qty' => 50,
        'reorder_qty' => 20,
        'is_active' => true,
    ]);
}

test('creates a draft purchase request from forecast suggestions and records the run', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $user = dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);
    $key = 'dfr-pr-001';

    $response = postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'idempotency_key' => $key,
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => '12.50',
            'notes' => 'Forecast line',
            'estimated_unit_price' => '2500',
        ]],
    ]))
        ->assertCreated()
        ->assertJsonPath('data.target_type', 'purchase_request')
        ->assertJsonPath('data.idempotent_replay', false)
        ->assertJsonPath('data.item_count', 1)
        ->assertJsonPath('data.total_requested_qty', '12.5000')
        ->assertJsonPath('data.document.type', 'purchase_request')
        ->assertJsonPath('data.document.status', 'draft');

    $prUlid = (string) $response->json('data.document.ulid');
    $prNumber = (string) $response->json('data.document.number');

    expect($prUlid)->toHaveLength(26)
        ->and($prNumber)->toStartWith('PR-');

    $run = DemandForecastReplenishmentRun::query()->where('idempotency_key', $key)->firstOrFail();
    $purchaseRequest = PurchaseRequest::query()->where('ulid', $prUlid)->firstOrFail();

    expect($run->ulid)->toHaveLength(26)
        ->and($run->company_id)->toBe($company->id)
        ->and($run->branch_id)->toBe($setup['branch']->id)
        ->and($run->purchase_request_id)->toBe($purchaseRequest->id)
        ->and($run->purchase_rfq_id)->toBeNull()
        ->and($run->item_count)->toBe(1)
        ->and((string) $run->total_requested_qty)->toBe('12.5000')
        ->and($run->created_by)->toBe($user->id)
        ->and($run->forecast_params_json['warehouse_id'])->toBe($setup['warehouse']->id)
        ->and($purchaseRequest->status)->toBe('draft')
        ->and($purchaseRequest->branch_id)->toBe($setup['branch']->id)
        ->and($purchaseRequest->department_id)->toBe($setup['department']->id)
        ->and($purchaseRequest->company_id)->toBe($company->id)
        ->and($purchaseRequest->pr_number)->toBe($prNumber)
        ->and($purchaseRequest->notes)->toBe('Generated from demand forecast');

    $item = $purchaseRequest->items()->firstOrFail();

    expect((string) $item->quantity)->toBe('12.50')
        ->and($item->unit_id)->toBe($setup['unit']->id)
        ->and($item->product_id)->toBe($setup['product']->id)
        ->and((string) $item->estimated_unit_price)->toBe('2500.00');
});

test('creates a draft purchase rfq with invited suppliers and defaults product unit', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $secondSupplier = Supplier::factory()->create([
        'branch_id' => $setup['branch']->id,
        'category_id' => $setup['supplierCategory']->id,
        'status' => 'active',
    ]);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_rfq.create']);
    $key = 'dfr-rfq-001';

    $response = postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
        'idempotency_key' => $key,
        'supplier_ids' => [$setup['supplier']->id, $secondSupplier->id],
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => '5.2500',
            'description' => 'Bahan baku forecast',
            'target_unit_price' => '1200',
        ]],
    ]))
        ->assertCreated()
        ->assertJsonPath('data.target_type', 'purchase_rfq')
        ->assertJsonPath('data.document.type', 'purchase_rfq')
        ->assertJsonPath('data.document.status', 'draft');

    $rfqUlid = (string) $response->json('data.document.ulid');
    $rfqNumber = (string) $response->json('data.document.number');
    $run = DemandForecastReplenishmentRun::query()->where('idempotency_key', $key)->firstOrFail();
    $rfq = PurchaseRfq::query()->where('ulid', $rfqUlid)->firstOrFail();

    expect($rfqNumber)->toStartWith('RFQ-')
        ->and($run->purchase_rfq_id)->toBe($rfq->id)
        ->and($run->purchase_request_id)->toBeNull()
        ->and((string) $run->total_requested_qty)->toBe('5.2500')
        ->and($run->forecast_params_json['supplier_ids'])->toBe([$setup['supplier']->id, $secondSupplier->id])
        ->and($rfq->status)->toBe('draft')
        ->and($rfq->company_id)->toBe($company->id)
        ->and($rfq->branch_id)->toBe($setup['branch']->id);

    $item = $rfq->items()->firstOrFail();

    expect((string) $item->quantity)->toBe('5.2500')
        ->and($item->product_id)->toBe($setup['product']->id)
        ->and($item->unit_id)->toBe($setup['unit']->id)
        ->and($item->description)->toBe('Bahan baku forecast')
        ->and((string) $item->target_unit_price)->toBe('1200.0000')
        ->and($rfq->suppliers()->pluck('supplier_id')->sort()->values()->all())
        ->toBe(collect([$setup['supplier']->id, $secondSupplier->id])->sort()->values()->all())
        ->and($rfq->suppliers()->where('status', PurchaseRfqSupplier::STATUS_INVITED)->count())->toBe(2);
});

test('idempotent replay returns the same run and draft while isolating the key per company', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $branchA2 = Branch::factory()->create(['company_id' => $company->id]);
    $setupA2 = dfrSetup($company, $branchA2);
    dfrActingUser($setup['branch'], [
        'stock_monitor',
        'purchase_request.create',
        'purchase_rfq.create',
    ]);
    $key = 'dfr-idem-001';
    $payload = dfrPayload($setup, ['idempotency_key' => $key]);

    $first = postJson('/api/reports/demand-forecast/replenishments', $payload)->assertCreated();

    postJson('/api/reports/demand-forecast/replenishments', $payload)
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.ulid', $first->json('data.ulid'))
        ->assertJsonPath('data.document.ulid', $first->json('data.document.ulid'));

    expect(DemandForecastReplenishmentRun::query()->where('idempotency_key', $key)->count())->toBe(1)
        ->and(PurchaseRequest::query()->count())->toBe(1);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
        'idempotency_key' => $key,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'demand_forecast.idempotency_key_conflict');

    dfrActingUser($setupA2['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA2, [
        'idempotency_key' => $key,
    ]))
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'demand_forecast.idempotency_key_conflict');

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherSetup = dfrSetup($otherCompany);
    dfrActingUser($otherSetup['branch'], ['stock_monitor', 'purchase_request.create']);

    $second = postJson('/api/reports/demand-forecast/replenishments', dfrPayload($otherSetup, [
        'idempotency_key' => $key,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.idempotent_replay', false)
        ->assertJsonPath('data.target_type', 'purchase_request')
        ->assertJsonPath('data.document.type', 'purchase_request')
        ->assertJsonPath('data.document.status', 'draft');

    expect($second->json('data.document.ulid'))->not->toBe($first->json('data.document.ulid'));

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($otherSetup, [
        'idempotency_key' => $key,
    ]))
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.ulid', $second->json('data.ulid'))
        ->assertJsonPath('data.document.ulid', $second->json('data.document.ulid'));

    $runs = DemandForecastReplenishmentRun::query()
        ->where('idempotency_key', $key)
        ->get()
        ->keyBy('company_id');

    expect($runs)->toHaveCount(2)
        ->and($runs->keys()->sort()->values()->all())
        ->toBe(collect([$company->id, $otherCompany->id])->sort()->values()->all())
        ->and($runs[$company->id]->purchase_request_id)
        ->toBe(PurchaseRequest::query()->where('company_id', $company->id)->firstOrFail()->id)
        ->and($runs[$otherCompany->id]->purchase_request_id)
        ->toBe(PurchaseRequest::query()->where('company_id', $otherCompany->id)->firstOrFail()->id)
        ->and(PurchaseRequest::query()->count())->toBe(2);
});

test('enforces forecast view permission and target create permission', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);

    dfrActingUser($setup['branch'], ['purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    dfrActingUser($setup['branch'], []);

    getJson('/api/reports/demand-forecast/replenishments')
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    dfrActingUser($setup['branch'], ['stock_monitor']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
    ]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_rfq.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
        'idempotency_key' => 'dfr-perm-rfq-ok',
    ]))->assertCreated();

    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'idempotency_key' => 'dfr-perm-pr-ok',
    ]))->assertCreated();
});

test('rejects foreign company and branch references before creating documents', function () {
    $company = dfrCompany();
    $branchA1 = Branch::factory()->create(['company_id' => $company->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $company->id]);
    $setupA1 = dfrSetup($company, $branchA1);
    $setupA2 = dfrSetup($company, $branchA2);
    $companyB = Company::factory()->create(['is_default' => false]);
    $setupB = dfrSetup($companyB);

    dfrActingUser($branchA1, [
        'stock_monitor',
        'purchase_request.create',
        'purchase_rfq.create',
    ]);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'branch_id' => $setupB['branch']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'warehouse_id' => $setupB['warehouse']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'items' => [[
            'product_id' => $setupB['product']->id,
            'quantity' => '1',
        ]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'target_type' => 'purchase_rfq',
        'supplier_ids' => [$setupB['supplier']->id],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'branch_id' => $setupA2['branch']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'warehouse_id' => $setupA2['warehouse']->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'items' => [[
            'product_id' => $setupA2['product']->id,
            'quantity' => '1',
        ]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'target_type' => 'purchase_rfq',
        'supplier_ids' => [$setupA2['supplier']->id],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(PurchaseRfq::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);

    $globalProduct = Product::factory()->create([
        'product_category_id' => $setupA1['category']->id,
        'unit_id' => $setupA1['unit']->id,
        'status' => 'active',
    ]);
    $globalProduct->forceFill(['company_id' => null, 'branch_id' => null])->save();

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'idempotency_key' => 'dfr-global-product',
        'items' => [[
            'product_id' => $globalProduct->id,
            'quantity' => '2',
        ]],
    ]))->assertCreated();

    $allBranchesUser = CreatesBranchScopedUser::make(
        $branchA1->id,
        ['stock_monitor', 'purchase_request.create'],
        ['view_all_branches'],
    );
    Sanctum::actingAs($allBranchesUser, ['*']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA2, [
        'idempotency_key' => 'dfr-all-branches',
    ]))->assertCreated();
});

test('rejects zero or negative quantities and invalid target or empty items', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrActingUser($setup['branch'], [
        'stock_monitor',
        'purchase_request.create',
        'purchase_rfq.create',
    ]);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => 0,
        ]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => -5,
        ]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [],
    ]))->assertUnprocessable()->assertJsonValidationErrors('items');

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_order',
    ]))->assertUnprocessable()->assertJsonValidationErrors('target_type');

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(PurchaseRfq::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});

test('history list returns runs scoped by company and branch', function () {
    $company = dfrCompany();
    $branchA1 = Branch::factory()->create(['company_id' => $company->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $company->id]);
    $setupA1 = dfrSetup($company, $branchA1);
    $setupA2 = dfrSetup($company, $branchA2);

    dfrActingUser($branchA1, ['stock_monitor', 'purchase_request.create']);
    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA1, [
        'idempotency_key' => 'dfr-hist-a1',
    ]))->assertCreated();

    dfrActingUser($branchA2, ['stock_monitor', 'purchase_request.create']);
    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setupA2, [
        'idempotency_key' => 'dfr-hist-a2',
    ]))->assertCreated();

    dfrActingUser($branchA1, ['stock_monitor']);
    getJson('/api/reports/demand-forecast/replenishments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.idempotency_key', 'dfr-hist-a1');

    $allBranchesUser = CreatesBranchScopedUser::make(
        $branchA1->id,
        ['stock_monitor'],
        ['view_all_branches'],
    );
    Sanctum::actingAs($allBranchesUser, ['*']);
    getJson('/api/reports/demand-forecast/replenishments')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $companyB = Company::factory()->create(['is_default' => false]);
    $setupB = dfrSetup($companyB);
    dfrActingUser($setupB['branch'], ['stock_monitor']);
    getJson('/api/reports/demand-forecast/replenishments')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('opt-in command supports dry run real run and idempotent second run', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrSeedForecast($setup);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--dry-run' => true,
    ])->assertSuccessful();

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertSuccessful();

    expect(PurchaseRequest::query()->count())->toBe(1)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(1);

    $run = DemandForecastReplenishmentRun::query()->firstOrFail();
    $purchaseRequest = PurchaseRequest::query()->firstOrFail();

    expect($run->target_type)->toBe('purchase_request')
        ->and($run->purchase_request_id)->toBe($purchaseRequest->id)
        ->and($run->item_count)->toBe(1)
        ->and((string) $run->total_requested_qty)->toBe('80.0000')
        ->and((string) $purchaseRequest->items()->firstOrFail()->quantity)->toBe('80.00')
        ->and($purchaseRequest->status)->toBe('draft');

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertSuccessful();

    expect(PurchaseRequest::query()->count())->toBe(1)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(1);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_rfq',
    ])->assertSuccessful();

    expect(PurchaseRfq::query()->count())->toBe(1)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(2);

    artisan('demand-forecast:generate-draft-replenishments', [])->assertFailed();
    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_order',
    ])->assertFailed();
    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--min-qty' => '1000',
    ])->assertSuccessful();

    expect(PurchaseRequest::query()->count())->toBe(1);

    $scheduled = collect(app(Schedule::class)->events())->contains(
        fn ($event): bool => str_contains((string) $event->command, 'demand-forecast:generate-draft-replenishments'),
    );

    expect($scheduled)->toBeFalse();
});

test('another company cannot pre-squat the deterministic cli daily key', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrSeedForecast($setup);

    $cliKey = sprintf(
        'demand-forecast:%d:%d:purchase_request:all:30:0.0100:%s',
        $company->id,
        $setup['branch']->id,
        Carbon::today()->toDateString(),
    );

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherSetup = dfrSetup($otherCompany);
    dfrActingUser($otherSetup['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($otherSetup, [
        'idempotency_key' => $cliKey,
    ]))->assertCreated();

    expect(DemandForecastReplenishmentRun::query()
        ->where('company_id', $otherCompany->id)
        ->where('idempotency_key', $cliKey)
        ->count())->toBe(1);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('would create')
        ->assertSuccessful();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertSuccessful();

    $runs = DemandForecastReplenishmentRun::query()
        ->where('idempotency_key', $cliKey)
        ->get()
        ->keyBy('company_id');

    expect($runs)->toHaveCount(2)
        ->and($runs[$company->id]->purchase_request_id)
        ->toBe(PurchaseRequest::query()->where('company_id', $company->id)->firstOrFail()->id)
        ->and($runs[$otherCompany->id]->purchase_request_id)
        ->toBe(PurchaseRequest::query()->where('company_id', $otherCompany->id)->firstOrFail()->id);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertSuccessful();

    expect(DemandForecastReplenishmentRun::query()->where('idempotency_key', $cliKey)->count())->toBe(2)
        ->and(PurchaseRequest::query()->where('company_id', $company->id)->count())->toBe(1)
        ->and(PurchaseRequest::query()->where('company_id', $otherCompany->id)->count())->toBe(1);
});

test('merges duplicate product lines, defaults unit and cost, and generates idempotency key when omitted', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);

    $payload = dfrPayload($setup, [
        'department_id' => null,
        'needed_by_date' => null,
        'notes' => null,
    ]);
    unset($payload['idempotency_key']);
    $payload['items'] = [
        [
            'product_id' => $setup['product']->id,
            'quantity' => '2',
        ],
        [
            'product_id' => $setup['product']->id,
            'quantity' => '3',
            'unit_id' => $setup['unit']->id,
            'notes' => 'Catatan gabungan',
        ],
        [
            'product_id' => $setup['product']->id,
            'quantity' => '1.5',
            'notes' => 'Catatan gabungan',
        ],
        [
            'product_id' => $setup['product']->id,
            'quantity' => '0.5',
        ],
    ];

    $response = postJson('/api/reports/demand-forecast/replenishments', $payload)
        ->assertCreated()
        ->assertJsonPath('data.item_count', 1)
        ->assertJsonPath('data.total_requested_qty', '7.0000');

    $run = DemandForecastReplenishmentRun::query()
        ->where('ulid', $response->json('data.ulid'))
        ->firstOrFail();
    $purchaseRequest = PurchaseRequest::query()
        ->where('ulid', $response->json('data.document.ulid'))
        ->firstOrFail();
    $item = $purchaseRequest->items()->firstOrFail();

    expect($run->idempotency_key)->toHaveLength(26)
        ->and($purchaseRequest->department_id)->toBeNull()
        ->and($purchaseRequest->required_date)->toBeNull()
        ->and($purchaseRequest->notes)->toBeNull()
        ->and((string) $item->quantity)->toBe('7.00')
        ->and($item->unit_id)->toBe($setup['unit']->id)
        ->and((string) $item->estimated_unit_price)->toBe('2500.00')
        ->and($item->notes)->toBe('Catatan gabungan');
});

test('rejects duplicate product lines that resolve to different units', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $alternateUnit = Unit::factory()->create(['company_id' => $company->id]);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [
            [
                'product_id' => $setup['product']->id,
                'quantity' => '1',
            ],
            [
                'product_id' => $setup['product']->id,
                'quantity' => '1',
                'unit_id' => $alternateUnit->id,
            ],
        ],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.1.unit_id');

    expect(PurchaseRequest::query()->count())->toBe(0);
});

test('rejects purchase request quantities that round below the minimum precision', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => '0.004',
        ]],
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.quantity');

    expect(PurchaseRequest::query()->count())->toBe(0);
});

test('rejects units owned by another company', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $otherCompany = Company::factory()->create(['is_default' => false]);
    $foreignUnit = Unit::factory()->create(['company_id' => $otherCompany->id]);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_request.create']);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'items' => [[
            'product_id' => $setup['product']->id,
            'quantity' => '1',
            'unit_id' => $foreignUnit->id,
        ]],
    ]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(PurchaseRequest::query()->count())->toBe(0);
});

test('replays a purchase rfq replenishment idempotently', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrActingUser($setup['branch'], ['stock_monitor', 'purchase_rfq.create']);
    $payload = dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
        'idempotency_key' => 'dfr-rfq-replay',
        'supplier_ids' => [$setup['supplier']->id],
    ]);

    $first = postJson('/api/reports/demand-forecast/replenishments', $payload)
        ->assertCreated()
        ->assertJsonPath('data.idempotent_replay', false);

    postJson('/api/reports/demand-forecast/replenishments', $payload)
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.ulid', $first->json('data.ulid'))
        ->assertJsonPath('data.document.type', 'purchase_rfq')
        ->assertJsonPath('data.document.ulid', $first->json('data.document.ulid'));

    expect(PurchaseRfq::query()->count())->toBe(1)
        ->and(DemandForecastReplenishmentRun::query()->where('idempotency_key', 'dfr-rfq-replay')->count())->toBe(1);
});

test('history list filters runs by target type', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    dfrActingUser($setup['branch'], [
        'stock_monitor',
        'purchase_request.create',
        'purchase_rfq.create',
    ]);

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'idempotency_key' => 'dfr-history-pr',
    ]))->assertCreated();

    postJson('/api/reports/demand-forecast/replenishments', dfrPayload($setup, [
        'target_type' => 'purchase_rfq',
        'idempotency_key' => 'dfr-history-rfq',
    ]))->assertCreated();

    getJson('/api/reports/demand-forecast/replenishments?target_type=purchase_rfq')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.target_type', 'purchase_rfq')
        ->assertJsonPath('data.0.idempotency_key', 'dfr-history-rfq');

    getJson('/api/reports/demand-forecast/replenishments?target_type=invalid')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('action rejects malformed target, idempotency key, branch, and items payloads directly', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $companyId = $company->id;
    $valid = dfrPayload($setup);

    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'target_type' => 'purchase_order'], $companyId),
        'target_type',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'idempotency_key' => ['not-a-string']], $companyId),
        'idempotency_key',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'idempotency_key' => '   '], $companyId),
        'idempotency_key',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'idempotency_key' => str_repeat('a', 192)], $companyId),
        'idempotency_key',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'branch_id' => 999999], $companyId),
        'branch_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'items' => 'not-an-array'], $companyId),
        'items',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => array_fill(0, 201, [
                'product_id' => $setup['product']->id,
                'quantity' => '1',
            ]),
        ], $companyId),
        'items',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'items' => ['not-an-array']], $companyId),
        'items.0',
    );

    expect(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});

test('action rejects invalid item fields, dates, and reference ids directly', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $companyId = $company->id;
    $valid = dfrPayload($setup);

    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [['product_id' => 'abc', 'quantity' => '1']],
        ], $companyId),
        'items.0.product_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [['product_id' => 999999, 'quantity' => '1']],
        ], $companyId),
        'items.0.product_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [['product_id' => $setup['product']->id, 'quantity' => 'abc']],
        ], $companyId),
        'items.0.quantity',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [[
                'product_id' => $setup['product']->id,
                'quantity' => '1',
                'estimated_unit_price' => '-5',
            ]],
        ], $companyId),
        'items.0.estimated_unit_price',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [[
                'product_id' => $setup['product']->id,
                'quantity' => '1',
                'unit_id' => 999999,
            ]],
        ], $companyId),
        'items.0.unit_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([
            ...$valid,
            'items' => [[
                'product_id' => $setup['product']->id,
                'quantity' => '1',
                'unit_id' => 'abc',
            ]],
        ], $companyId),
        'items.0.unit_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'department_id' => 999999], $companyId),
        'department_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'warehouse_id' => 999999], $companyId),
        'warehouse_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'warehouse_id' => 'abc'], $companyId),
        'warehouse_id',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'supplier_ids' => 'not-an-array'], $companyId),
        'supplier_ids',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'supplier_ids' => [999999]], $companyId),
        'supplier_ids.0',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'needed_by_date' => 20260615], $companyId),
        'needed_by_date',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'needed_by_date' => '15-06-2026'], $companyId),
        'needed_by_date',
    );
    dfrExpectValidationError(
        fn () => dfrExecuteAction([...$valid, 'needed_by_date' => '2026-06-14'], $companyId),
        'needed_by_date',
    );

    expect(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});

test('action enforces company and branch scope guards directly', function () {
    $company = dfrCompany();
    $branchA1 = Branch::factory()->create(['company_id' => $company->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $company->id]);
    $setupA1 = dfrSetup($company, $branchA1);
    $setupA2 = dfrSetup($company, $branchA2);
    $companyB = Company::factory()->create(['is_default' => false]);
    $setupB = dfrSetup($companyB);
    $companyId = $company->id;

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, ['branch_id' => $setupB['branch']->id]),
        $companyId,
    ));

    $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $branchA1->id]);
    $foreignWarehouse->forceFill(['company_id' => $companyB->id])->save();
    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, ['warehouse_id' => $foreignWarehouse->id]),
        $companyId,
    ));

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, ['warehouse_id' => $setupA2['warehouse']->id]),
        $companyId,
    ));

    $globalWarehouse = Warehouse::factory()->create(['branch_id' => $branchA1->id]);
    $globalWarehouse->forceFill(['company_id' => null, 'branch_id' => null])->save();
    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, ['warehouse_id' => $globalWarehouse->id]),
        $companyId,
    ));

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, [
            'target_type' => 'purchase_rfq',
            'supplier_ids' => [$setupB['supplier']->id],
        ]),
        $companyId,
    ));

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, [
            'target_type' => 'purchase_rfq',
            'supplier_ids' => [$setupA2['supplier']->id],
        ]),
        $companyId,
    ));

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, [
            'items' => [['product_id' => $setupB['product']->id, 'quantity' => '1']],
        ]),
        $companyId,
    ));

    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA1, [
            'items' => [['product_id' => $setupA2['product']->id, 'quantity' => '1']],
        ]),
        $companyId,
    ));

    $actor = CreatesBranchScopedUser::make($branchA1->id, [
        'stock_monitor',
        'purchase_request.create',
    ]);
    dfrExpectScopeForbidden(fn () => dfrExecuteAction(
        dfrPayload($setupA2),
        $companyId,
        $actor,
    ));

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(PurchaseRfq::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});

test('action accepts numeric string product ids and empty supplier ids', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);

    $result = dfrExecuteAction(dfrPayload($setup, [
        'idempotency_key' => 'dfr-direct-string-id',
        'supplier_ids' => '',
        'items' => [[
            'product_id' => (string) $setup['product']->id,
            'quantity' => '2.5',
        ]],
    ]), $company->id);

    expect($result['idempotent_replay'])->toBeFalse()
        ->and($result['document'])->toBeInstanceOf(PurchaseRequest::class)
        ->and($result['document']->items()->firstOrFail()->unit_id)->toBe($setup['unit']->id);
});

test('action accepts branch and warehouse with null company id via default company fallback', function () {
    $company = dfrCompany();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $branch->forceFill(['company_id' => null])->save();
    $setup = dfrSetup($company, $branch);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $warehouse->forceFill(['company_id' => null])->save();

    $result = dfrExecuteAction(dfrPayload($setup, [
        'idempotency_key' => 'dfr-direct-null-company',
        'warehouse_id' => $warehouse->id,
    ]), $company->id);

    expect($result['document'])->toBeInstanceOf(PurchaseRequest::class)
        ->and($result['run']->forecast_params_json['warehouse_id'])->toBe($warehouse->id);
});

test('command rejects invalid options, unknown companies or branches, and mismatched warehouse scope', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);
    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherSetup = dfrSetup($otherCompany);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranchWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $nullCompanyBranch = Branch::factory()->create(['company_id' => $company->id]);
    $nullCompanyBranch->forceFill(['company_id' => null])->save();
    $nullCompanySetup = dfrSetup($company, $nullCompanyBranch);
    dfrSeedForecast($setup);
    dfrSeedForecast($nullCompanySetup);

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => 'abc',
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--warehouse' => 'abc',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--days' => '45',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--min-qty' => 'abc',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => 999999,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => 999999,
        '--target' => 'purchase_request',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $otherSetup['branch']->id,
        '--target' => 'purchase_request',
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--warehouse' => 999999,
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--warehouse' => $otherBranchWarehouse->id,
    ])->assertFailed();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => (string) $company->id,
        '--branch' => (string) $setup['branch']->id,
        '--target' => 'purchase_request',
        '--warehouse' => (string) $setup['warehouse']->id,
        '--days' => '60',
        '--dry-run' => true,
    ])->assertSuccessful();

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $nullCompanyBranch->id,
        '--target' => 'purchase_request',
        '--dry-run' => true,
    ])->assertSuccessful();

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});

test('command reports action validation failures without creating drafts', function () {
    $company = dfrCompany();
    $setup = dfrSetup($company);

    $this->mock(DemandForecastService::class, function ($mock) use ($setup): void {
        $mock->shouldReceive('forecast')->once()->andReturn([
            'rows' => [[
                'product' => ['id' => $setup['product']->id],
                'suggested_reorder_qty' => '0.004',
            ]],
        ]);
    });

    artisan('demand-forecast:generate-draft-replenishments', [
        '--company' => $company->id,
        '--branch' => $setup['branch']->id,
        '--target' => 'purchase_request',
        '--min-qty' => '0',
    ])->assertFailed();

    expect(PurchaseRequest::query()->count())->toBe(0)
        ->and(DemandForecastReplenishmentRun::query()->count())->toBe(0);
});
