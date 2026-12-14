<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\ApPayment;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ArReceipt;
use App\Models\AssetCategory;
use App\Models\AssetDepreciationRun;
use App\Models\AssetLocation;
use App\Models\AssetMaintenance;
use App\Models\AssetModel;
use App\Models\AssetMovement;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Concerns\HasPublicUlid;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\InventoryStocktake;
use App\Models\JournalEntry;
use App\Models\MobileAppRelease;
use App\Models\PeriodClosing;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\Position;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPrice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RecurringJournal;
use App\Models\ReportConfiguration;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierCategory;
use App\Models\SupplierReturn;
use App\Models\Unit;
use App\Models\User;
use App\Models\VehicleDriver;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use App\Models\VehicleUnit;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * Inventaris resmi 52 model legacy ber-route API (#817,
 * docs/roadmap/v1.9-v2.0-roadmap.md §3.1): 16 + 9 + 12 + 15.
 *
 * @return list<class-string<Model>>
 */
function all52LegacyUlidModels(): array
{
    return [
        // Gelombang 1 — Master & Organisasi (16).
        Branch::class,
        Department::class,
        Position::class,
        Employee::class,
        User::class,
        Customer::class,
        CustomerCategory::class,
        Supplier::class,
        SupplierCategory::class,
        Product::class,
        ProductCategory::class,
        ProductPrice::class,
        Unit::class,
        Warehouse::class,
        DeviceToken::class,
        MobileAppRelease::class,

        // Gelombang 2 — Akuntansi & Pelaporan (9).
        Account::class,
        AccountMapping::class,
        CoaVersion::class,
        FiscalYear::class,
        JournalEntry::class,
        RecurringJournal::class,
        PeriodClosing::class,
        BankReconciliation::class,
        ReportConfiguration::class,

        // Gelombang 3 — Pengadaan, AR/AP & Persediaan (12).
        PurchaseRequest::class,
        PurchaseOrder::class,
        GoodsReceipt::class,
        SupplierBill::class,
        SupplierReturn::class,
        ApPayment::class,
        CustomerInvoice::class,
        ArReceipt::class,
        CreditNote::class,
        InventoryStocktake::class,
        StockAdjustment::class,
        StockTransfer::class,

        // Gelombang 4 — Aset, Armada & Workflow (15).
        AssetCategory::class,
        AssetLocation::class,
        AssetModel::class,
        AssetMovement::class,
        AssetMaintenance::class,
        AssetDepreciationRun::class,
        VehicleUnit::class,
        VehicleDriver::class,
        VehicleLoan::class,
        VehicleLoanPickup::class,
        VehicleLoanReturn::class,
        ApprovalFlow::class,
        ApprovalDelegation::class,
        ApprovalRequest::class,
        Pipeline::class,
    ];
}

test('inventaris 52 model legacy gelombang 1-4 lengkap dan memakai HasPublicUlid', function () {
    $models = all52LegacyUlidModels();

    expect($models)->toHaveCount(52)
        ->and(array_unique($models))->toHaveCount(52);

    $issues = [];

    foreach ($models as $class) {
        if (! class_exists($class)) {
            $issues[] = "{$class}: class tidak ditemukan";

            continue;
        }

        $model = new $class;

        if (! in_array(HasPublicUlid::class, class_uses_recursive($class), true)) {
            $issues[] = "{$class}: tidak memakai HasPublicUlid";
        }

        if ($model->getRouteKeyName() !== 'ulid') {
            $issues[] = "{$class}: route key bukan ulid";
        }

        if ($model->uniqueIds() !== ['ulid']) {
            $issues[] = "{$class}: uniqueIds bukan ['ulid']";
        }
    }

    expect($issues)->toBe([]);
});

test('setiap tabel 52 model punya kolom ulid char(26) NOT NULL dengan unique index', function () {
    $issues = [];

    foreach (all52LegacyUlidModels() as $class) {
        $table = (new $class)->getTable();
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        if ($column === null) {
            $issues[] = "{$table}: kolom ulid tidak ada";

            continue;
        }

        if ($column['type'] !== 'char(26)') {
            $issues[] = "{$table}: tipe {$column['type']} bukan char(26)";
        }

        if ($column['nullable'] !== false) {
            $issues[] = "{$table}: kolom ulid masih nullable";
        }

        if (! Schema::hasIndex($table, ['ulid'], 'unique')) {
            $issues[] = "{$table}: unique index ulid tidak ada";
        }
    }

    expect($issues)->toBe([]);
});

test('strict mode runtime menolak fallback numerik untuk semua 52 model', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $logger = Mockery::mock();
    $logger->shouldReceive('info');
    Log::shouldReceive('channel')->andReturn($logger);

    $ulid = (string) Str::ulid();
    $issues = [];

    foreach (all52LegacyUlidModels() as $class) {
        $model = new $class;

        $numeric = $model->resolveRouteBindingQuery($model->newQuery(), '7', null);
        if (! str_contains($numeric->toSql(), '1 = 0') || $numeric->getBindings() !== []) {
            $issues[] = "{$class}: id numerik tidak ditolak saat fallback nonaktif";
        }

        $byUlid = $model->resolveRouteBindingQuery($model->newQuery(), $ulid, null);
        if (! str_contains($byUlid->toSql(), 'ulid') || $byUlid->getBindings() !== [strtolower($ulid)]) {
            $issues[] = "{$class}: binding ULID tidak memakai kolom ulid";
        }
    }

    expect($issues)->toBe([]);
});

test('runtime fallback aktif tetap mengarahkan id numerik ke primary key', function () {
    config(['ulid.numeric_route_fallback' => true]);

    $logger = Mockery::mock();
    $logger->shouldReceive('info');
    Log::shouldReceive('channel')->andReturn($logger);

    $issues = [];

    foreach (all52LegacyUlidModels() as $class) {
        $model = new $class;
        $query = $model->resolveRouteBindingQuery($model->newQuery(), '7', null);

        if (str_contains($query->toSql(), '1 = 0') || ! str_contains($query->toSql(), 'id') || $query->getBindings() !== ['7']) {
            $issues[] = "{$class}: fallback numerik tidak aktif";
        }
    }

    expect($issues)->toBe([]);
});

test('record nyata tiap gelombang menolak id numerik dan menerima ULID saat strict mode', function () {
    $records = [
        Branch::factory()->create(),
        FiscalYear::factory()->create(),
        PurchaseRequest::factory()->create(['status' => 'draft']),
        Pipeline::factory()->create(),
    ];

    config(['ulid.numeric_route_fallback' => false]);

    foreach ($records as $record) {
        $class = $record::class;
        $model = new $class;

        expect($model->resolveRouteBinding((string) $record->id))->toBeNull();

        $resolved = $model->resolveRouteBinding($record->ulid);

        expect($resolved)->not->toBeNull()
            ->and($resolved->getKey())->toBe($record->getKey());
    }

    config(['ulid.numeric_route_fallback' => true]);

    foreach ($records as $record) {
        $class = $record::class;
        $resolved = (new $class)->resolveRouteBinding((string) $record->id);

        expect($resolved)->not->toBeNull()
            ->and($resolved->getKey())->toBe($record->getKey());
    }
});

test('EntityStateController dan EntityApprovalHistoryController mengikuti config fallback runtime', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['pipeline']), ['*']);

    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    $pipeline = Pipeline::factory()->create([
        'code' => 'purchase_order_ulid_audit',
        'entity_type' => PurchaseOrder::class,
        'is_active' => true,
    ]);
    PipelineState::factory()->create([
        'pipeline_id' => $pipeline->id,
        'code' => 'draft',
        'type' => 'initial',
        'sort_order' => 0,
    ]);

    config(['ulid.numeric_route_fallback' => false]);

    getJson("/api/entity-states/purchase_order/{$order->id}")->assertNotFound();
    getJson("/api/entity-states/purchase_order/{$order->ulid}")->assertSuccessful();

    getJson("/api/entity-states/purchase_order/{$order->id}/approvals")->assertNotFound();
    getJson("/api/entity-states/purchase_order/{$order->ulid}/approvals")->assertOk();

    config(['ulid.numeric_route_fallback' => true]);

    getJson("/api/entity-states/purchase_order/{$order->id}")->assertSuccessful();
    getJson("/api/entity-states/purchase_order/{$order->id}/approvals")->assertOk();
});

test('frontend tidak membangun URL dari id mentah untuk 52 entitas', function () {
    $entityConfigs = collect(File::files(resource_path('js/utils/entity-configs')))
        ->map(fn ($file) => file_get_contents($file->getPathname()))
        ->implode("\n");

    expect($entityConfigs)->toBeString()
        ->and($entityConfigs)->not->toMatch('/identifierKey:\s*[\'"]id[\'"]/');

    $offenders = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (preg_match('/identifierKey:\s*[\'"]id[\'"]/', $contents) === 1) {
            $offenders[] = $file->getRelativePathname() . ': identifierKey id';
        }

        if (preg_match('/(navigate|href|to=|targetUrl|path|url)[^\n]*\/\$\{[a-zA-Z_$][\w$]*\.id\}/i', $contents) === 1) {
            $offenders[] = $file->getRelativePathname() . ': URL path dari id mentah';
        }
    }

    expect($offenders)->toBe([]);
});
