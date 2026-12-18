<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Unit;
use App\Models\WorkCenter;
use App\Models\WorkCenterScheduledOperation;
use App\Models\WorkCenterScheduleRun;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class)->group('finite-crp');

function demoFiniteCrpSeeder(): Seeder
{
    return require database_path('seeders/demo/finite-crp.php');
}

/**
 * @return array{runs: int, operations: int}
 */
function demoFiniteCrpCounts(int $companyId): array
{
    return [
        'runs' => WorkCenterScheduleRun::query()->where('company_id', $companyId)->count(),
        'operations' => WorkCenterScheduledOperation::query()->where('company_id', $companyId)->count(),
    ];
}

/**
 * @return array<string, mixed>
 */
function demoFiniteCrpMasterData(): array
{
    Company::query()->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $unit = Unit::factory()->create();
    $finished = Product::factory()->finishedGood()->create([
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $material = Product::factory()->rawMaterial()->create([
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->active()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'standard_batch_size' => '1.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '1.0000',
        'waste_percentage' => '0.00',
        'unit_id' => $unit->id,
    ]);
    $center = WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => 'WC-DEMO-CRP-01',
        'name' => 'Stasiun Perakitan Rangka Kursi',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
    ]);
    $routing = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $line->id,
        'code' => 'RT-CRP-2026-01',
        'name' => 'Routing Penjadwalan Kursi Kerja',
        'is_default' => true,
        'is_active' => true,
    ]);
    $operation = BomRoutingOperation::query()->create([
        'bom_routing_id' => $routing->id,
        'sequence' => 10,
        'work_center_id' => $center->id,
        'operation_name' => 'Perakitan Rangka Kursi',
        'setup_minutes' => '120.00',
        'run_minutes_per_unit' => '15.0000',
    ]);
    $order = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'product_id' => $finished->id,
        'unit_id' => $unit->id,
        'bom_version_id' => $version->id,
        'quantity' => '12.00',
        'quantity_completed' => '0.0000',
        'status' => ProductionOrder::STATUS_RELEASED,
        'planned_start_date' => '2026-03-02',
        'planned_end_date' => '2026-03-10',
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'center' => $center,
        'operation' => $operation,
        'order' => $order,
    ];
}

it('mengembalikan anonymous seeder dan tidak menulis baris tanpa data induk', function () {
    Company::query()->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $seeder = demoFiniteCrpSeeder();

    expect($seeder)->toBeInstanceOf(Seeder::class);

    $seeder->run();

    expect(demoFiniteCrpCounts($company->id))->toBe(['runs' => 0, 'operations' => 0]);
});

it('mengisi run simulated dan applied secara idempoten', function () {
    $data = demoFiniteCrpMasterData();
    $companyId = (int) $data['company']->id;
    $seeder = demoFiniteCrpSeeder();
    $seeder->run();

    $before = demoFiniteCrpCounts($companyId);
    $runUlids = WorkCenterScheduleRun::query()->where('company_id', $companyId)->orderBy('id')->pluck('ulid')->all();
    $operationUlids = WorkCenterScheduledOperation::query()->where('company_id', $companyId)->orderBy('id')->pluck('ulid')->all();

    expect($before['runs'])->toBe(2)
        ->and($before['operations'])->toBeGreaterThan(0);

    $seeder->run();

    expect(demoFiniteCrpCounts($companyId))->toBe($before)
        ->and(WorkCenterScheduleRun::query()->where('company_id', $companyId)->orderBy('id')->pluck('ulid')->all())->toBe($runUlids)
        ->and(WorkCenterScheduledOperation::query()->where('company_id', $companyId)->orderBy('id')->pluck('ulid')->all())->toBe($operationUlids);

    $runs = WorkCenterScheduleRun::query()->where('company_id', $companyId)->orderBy('id')->get();

    expect($runs->pluck('run_number')->all())->toBe([
        'WCS-20260302-CRP001',
        'WCS-20260309-CRP002',
    ])
        ->and($runs->pluck('status')->all())->toBe([
            WorkCenterScheduleRun::STATUS_SIMULATED,
            WorkCenterScheduleRun::STATUS_APPLIED,
        ])
        ->and($runs->every(fn (WorkCenterScheduleRun $run): bool => strlen($run->ulid) === 26))->toBeTrue()
        ->and($runs[1]->applied_at)->not->toBeNull();

    foreach (WorkCenterScheduledOperation::query()->where('company_id', $companyId)->get() as $operation) {
        expect(bccomp((string) $operation->daily_utilization_pct, '100.00', 2))->toBeLessThanOrEqual(0)
            ->and((string) $operation->allocated_minutes)->not->toBe('0.00');
    }
});

it('tidak memuat penanda data terlarang atau merek', function () {
    $data = demoFiniteCrpMasterData();
    $seeder = demoFiniteCrpSeeder();
    $seeder->run();

    $source = File::get(database_path('seeders/demo/finite-crp.php'));
    $visible = WorkCenterScheduleRun::query()
        ->where('company_id', $data['company']->id)
        ->get(['run_number', 'summary_json'])
        ->toJson();

    expect($source)->not->toMatch('/\b(sample|dummy|test|contoh|lorem)\b/i')
        ->and($source)->not->toMatch('/gmedia/i')
        ->and($visible)->not->toMatch('/\b(sample|dummy|test|contoh|lorem)\b/i')
        ->and($visible)->not->toMatch('/gmedia/i');
});
