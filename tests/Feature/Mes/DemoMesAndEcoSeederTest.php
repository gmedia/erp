<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Models\MesOperationLog;
use App\Models\MesWorkSession;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\DemoAdvancedManufacturingSeeder;
use Database\Seeders\DemoMasterData;
use Database\Seeders\ManufacturingDemoSeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\ProductSampleDataSeeder;
use Database\Seeders\UnitSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('mes');

/**
 * Prasyarat demo manufaktur + master produk + aktor/operator untuk menguji
 * drop-in seeder MES dan ECO secara mandiri.
 */
function demoMesAndEcoSetup(): void
{
    seed(BranchSeeder::class);
    seed(WarehouseSeeder::class);
    seed(ProductCategorySeeder::class);
    seed(UnitSeeder::class);
    seed(CoaSeeder::class);

    User::factory()->create([
        'name' => 'Admin User',
        'email' => config('app.admin'),
    ]);
    User::factory()->create([
        'name' => 'Hendra Wijaya',
        'email' => 'manager.hr@example.com',
    ]);

    $branch = Branch::query()
        ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
        ->firstOrFail();

    Supplier::factory()->create(['branch_id' => $branch->id]);

    seed(ManufacturingDemoSeeder::class);
    seed(ProductSampleDataSeeder::class);
    seed(DemoAdvancedManufacturingSeeder::class);

    Employee::factory()->create([
        'employee_id' => 'EMP-000006',
        'name' => 'Budi Santoso',
        'email' => 'budi.santoso@example.com',
        'user_id' => null,
    ]);
    Employee::factory()->create([
        'employee_id' => 'EMP-000007',
        'name' => 'Agus Setiawan',
        'email' => 'agus.setiawan@example.com',
        'user_id' => null,
    ]);
    Employee::factory()->create([
        'employee_id' => 'EMP-000008',
        'name' => 'Joko Susilo',
        'email' => 'joko.susilo@example.com',
        'user_id' => null,
    ]);
}

/**
 * @return array<string, int>
 */
function demoMesAndEcoCounts(): array
{
    return [
        'ecos' => EngineeringChangeOrder::query()->count(),
        'impacts' => EngineeringChangeOrderImpact::query()->count(),
        'sessions' => MesWorkSession::query()->count(),
        'logs' => MesOperationLog::query()->count(),
        'bom_versions' => BomVersion::query()->count(),
        'bom_lines' => BillOfMaterial::query()->count(),
        'lots' => ProductLot::query()->count(),
    ];
}

afterEach(function (): void {
    Carbon::setTestNow();
});

test('drop-in seeder mengembalikan anonymous Seeder dan mengisi ECO serta MES realistis', function () {
    demoMesAndEcoSetup();

    $seeder = require database_path('seeders/demo/mes-and-eco.php');

    expect($seeder)->toBeInstanceOf(Seeder::class)
        ->and((new ReflectionClass($seeder))->isAnonymous())->toBeTrue();

    $seeder->run();

    $ecos = EngineeringChangeOrder::query()->get();

    expect($ecos->pluck('eco_number')->sort()->values()->all())->toBe([
        'ECO-2026-0001',
        'ECO-2026-0002',
        'ECO-2026-0003',
        'ECO-2026-0004',
    ])->and($ecos->pluck('status')->unique()->sort()->values()->all())->toBe([
        EngineeringChangeOrder::STATUS_APPLIED,
        EngineeringChangeOrder::STATUS_APPROVED,
        EngineeringChangeOrder::STATUS_DRAFT,
        EngineeringChangeOrder::STATUS_SUBMITTED,
    ]);

    $applied = EngineeringChangeOrder::query()->where('eco_number', 'ECO-2026-0001')->firstOrFail();
    $futureApproved = EngineeringChangeOrder::query()->where('eco_number', 'ECO-2026-0002')->firstOrFail();

    expect($applied->status)->toBe(EngineeringChangeOrder::STATUS_APPLIED)
        ->and($applied->applied_at)->not->toBeNull()
        ->and($futureApproved->status)->toBe(EngineeringChangeOrder::STATUS_APPROVED)
        ->and($futureApproved->effective_date->isFuture())->toBeTrue();

    $holdImpact = EngineeringChangeOrderImpact::query()
        ->where('disposition', EngineeringChangeOrderImpact::DISPOSITION_HOLD_FOR_REVIEW)
        ->with('eco')
        ->first();

    expect($holdImpact)->not->toBeNull()
        ->and($holdImpact->eco->status)->toBeIn([
            EngineeringChangeOrder::STATUS_DRAFT,
            EngineeringChangeOrder::STATUS_SUBMITTED,
        ]);

    $sessions = MesWorkSession::query()
        ->with(['productionOrder', 'workCenter'])
        ->get();

    expect($sessions->pluck('status')->unique()->sort()->values()->all())->toBe([
        MesWorkSession::STATUS_ACTIVE,
        MesWorkSession::STATUS_COMPLETED,
        MesWorkSession::STATUS_PAUSED,
    ]);

    $openSessions = $sessions->whereIn('status', [
        MesWorkSession::STATUS_ACTIVE,
        MesWorkSession::STATUS_PAUSED,
    ]);

    expect($openSessions)->not->toBeEmpty()
        ->and($openSessions->every(
            fn (MesWorkSession $session): bool => in_array(
                $session->productionOrder?->status,
                [ProductionOrder::STATUS_RELEASED, ProductionOrder::STATUS_IN_PROGRESS],
                true,
            ),
        ))->toBeTrue()
        ->and($openSessions->every(
            fn (MesWorkSession $session): bool => $session->workCenter !== null,
        ))->toBeTrue();

    $scanLog = MesOperationLog::query()
        ->where('event_type', MesOperationLog::EVENT_SCAN_MATERIAL)
        ->whereNotNull('resolved_product_lot_id')
        ->with('resolvedLot')
        ->first();

    expect($scanLog)->not->toBeNull()
        ->and($scanLog->scanned_gs1_raw)->toStartWith('(01)08991234567891(17)270200(10)LOT-BUSA-2612(30)')
        ->and($scanLog->resolvedLot?->lot_number)->toBe('LOT-BUSA-2612');

    expect(MesOperationLog::query()->where('event_type', MesOperationLog::EVENT_RECORD_OUTPUT)->exists())->toBeTrue()
        ->and(MesOperationLog::query()->where('event_type', MesOperationLog::EVENT_RECORD_SCRAP)->exists())->toBeTrue();
});

test('data demo MES dan ECO bebas penanda sample dummy test contoh atau lorem', function () {
    demoMesAndEcoSetup();

    (require database_path('seeders/demo/mes-and-eco.php'))->run();

    $texts = collect()
        ->merge(
            EngineeringChangeOrder::query()
                ->get(['eco_number', 'title', 'change_reason', 'impact_summary', 'rejection_reason'])
                ->flatMap(fn (EngineeringChangeOrder $eco): array => [
                    $eco->eco_number,
                    $eco->title,
                    $eco->change_reason,
                    $eco->impact_summary,
                    $eco->rejection_reason,
                ]),
        )
        ->merge(
            EngineeringChangeOrderImpact::query()
                ->get(['disposition', 'notes'])
                ->flatMap(fn (EngineeringChangeOrderImpact $impact): array => [
                    $impact->disposition,
                    $impact->notes,
                ]),
        )
        ->merge(MesWorkSession::query()->pluck('status'))
        ->merge(
            MesOperationLog::query()
                ->get(['event_type', 'scrap_reason_code', 'scanned_gs1_raw'])
                ->flatMap(fn (MesOperationLog $log): array => [
                    $log->event_type,
                    $log->scrap_reason_code,
                    $log->scanned_gs1_raw,
                ]),
        )
        ->merge(BomVersion::query()->whereNotNull('notes')->pluck('notes'))
        ->merge(
            ProductLot::query()
                ->where('lot_number', 'LOT-BUSA-2612')
                ->get(['lot_number', 'notes'])
                ->flatMap(fn (ProductLot $lot): array => [
                    $lot->lot_number,
                    $lot->notes,
                ]),
        )
        ->filter()
        ->implode(' | ');

    expect($texts)->not->toBeEmpty();

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $marker) {
        expect(mb_strtolower($texts))->not->toContain($marker);
    }
});

test('seeder menjaga invarian satu versi BOM aktif per header', function () {
    demoMesAndEcoSetup();

    (require database_path('seeders/demo/mes-and-eco.php'))->run();

    $headers = BomHeader::query()->with('versions')->get();

    expect($headers)->not->toBeEmpty();

    foreach ($headers as $header) {
        expect($header->versions->where('status', BomVersion::STATUS_ACTIVE)->count())
            ->toBe(1, "Header {$header->code} harus punya tepat satu versi aktif");
    }

    $duplicateActive = BomVersion::query()
        ->selectRaw('bom_header_id, COUNT(*) as active_count')
        ->where('status', BomVersion::STATUS_ACTIVE)
        ->groupBy('bom_header_id')
        ->havingRaw('COUNT(*) > 1')
        ->count();

    expect($duplicateActive)->toBe(0);
});

test('seeder idempoten saat dijalankan ulang', function () {
    demoMesAndEcoSetup();

    (require database_path('seeders/demo/mes-and-eco.php'))->run();

    $firstCounts = demoMesAndEcoCounts();
    $firstEcoUlids = EngineeringChangeOrder::query()->orderBy('id')->pluck('ulid')->all();
    $firstSessionUlids = MesWorkSession::query()->orderBy('id')->pluck('ulid')->all();
    $firstLogUlids = MesOperationLog::query()->orderBy('id')->pluck('ulid')->all();

    (require database_path('seeders/demo/mes-and-eco.php'))->run();

    expect(demoMesAndEcoCounts())->toBe($firstCounts)
        ->and(EngineeringChangeOrder::query()->orderBy('id')->pluck('ulid')->all())->toBe($firstEcoUlids)
        ->and(MesWorkSession::query()->orderBy('id')->pluck('ulid')->all())->toBe($firstSessionUlids)
        ->and(MesOperationLog::query()->orderBy('id')->pluck('ulid')->all())->toBe($firstLogUlids)
        ->and($firstCounts['ecos'])->toBe(4)
        ->and($firstCounts['impacts'])->toBe(2)
        ->and($firstCounts['sessions'])->toBe(3)
        ->and($firstCounts['logs'])->toBe(15);
});

test('seeder tidak mengisi data di lingkungan production', function () {
    demoMesAndEcoSetup();

    $before = demoMesAndEcoCounts();

    $this->app['env'] = 'production';

    (require database_path('seeders/demo/mes-and-eco.php'))->run();

    expect(demoMesAndEcoCounts())->toBe($before)
        ->and(EngineeringChangeOrder::query()->count())->toBe(0)
        ->and(MesWorkSession::query()->count())->toBe(0)
        ->and(MesOperationLog::query()->count())->toBe(0)
        ->and(ProductLot::query()->where('lot_number', 'LOT-BUSA-2612')->exists())->toBeFalse();
});
