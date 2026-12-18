<?php

use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Models\User;
use App\Support\ExportStorage;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('itgc-audit');

function demoItgcAuditSeederInstance(): Seeder
{
    $seeder = require database_path('seeders/demo/itgc-audit.php');

    expect($seeder)->toBeInstanceOf(Seeder::class);

    return $seeder;
}

function runDemoItgcAuditSeeder(): void
{
    $seeder = demoItgcAuditSeederInstance();
    $seeder->setContainer(app());
    $seeder->__invoke();
}

function seedDemoItgcAuditFixtures(): array
{
    Storage::fake(ExportStorage::privateDiskName());

    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->first();

    if ($company === null) {
        $company = Company::factory()->create([
            'name' => 'PT Nusantara Logistik',
            'is_default' => true,
            'is_active' => true,
        ]);
    } else {
        $company->update(['is_default' => true, 'is_active' => true]);
    }

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    User::factory()->create(['email' => config('app.admin')]);

    return [$company, $fiscalYear];
}

test('demo seeder returns a Seeder instance', function () {
    seedDemoItgcAuditFixtures();

    expect(demoItgcAuditSeederInstance())->toBeInstanceOf(Seeder::class);
});

test('demo seeder creates a completed realistic ITGC package with five control summaries and a downloadable archive', function () {
    [$company, $fiscalYear] = seedDemoItgcAuditFixtures();

    runDemoItgcAuditSeeder();

    $package = ItgcAuditPackage::query()->sole();

    expect($package->company_id)->toBe($company->id)
        ->and($package->fiscal_year_id)->toBe($fiscalYear->id)
        ->and($package->status)->toBe(ItgcAuditPackage::STATUS_COMPLETED)
        ->and($package->period_start?->toDateString())->toBe('2026-01-01')
        ->and($package->period_end?->toDateString())->toBe('2026-12-31')
        ->and($package->package_code)->toMatch('/^ITGC-20260101-20261231-[A-Z0-9]{8}$/')
        ->and($package->manifest_sha256)->toMatch('/^[a-f0-9]{64}$/')
        ->and($package->archive_size_bytes)->toBeGreaterThan(0)
        ->and($package->generated_by)->not->toBeNull()
        ->and($package->controls_summary_json)->toHaveKeys([
            'AC-01',
            'AC-02',
            'CM-01',
            'OP-01',
            'BC-01',
            'summary',
        ]);

    foreach (['AC-01', 'AC-02', 'CM-01', 'OP-01', 'BC-01'] as $controlCode) {
        $control = $package->controls_summary_json[$controlCode];

        expect($control)->toHaveKeys(['name', 'status', 'findings_count'])
            ->and($control['name'])->not->toBeEmpty()
            ->and($control['status'])->toBeIn(['pass', 'warning'])
            ->and($control['findings_count'])->toBeInt()->toBeGreaterThanOrEqual(0);
    }

    $summary = $package->controls_summary_json['summary'];
    expect($summary['pass'] + $summary['warning'])->toBe(5);

    $disk = Storage::disk(ExportStorage::privateDiskName());
    expect($disk->exists($package->archive_path))->toBeTrue()
        ->and(str_starts_with((string) $disk->get($package->archive_path), 'PK'))->toBeTrue();

    $visibleText = implode(' ', [
        $package->package_code,
        json_encode($package->controls_summary_json, JSON_THROW_ON_ERROR),
        $package->manifest_sha256,
        $package->archive_path,
        File::get(database_path('seeders/demo/itgc-audit.php')),
    ]);

    expect($visibleText)->not->toMatch('/\b(sample|dummy|test|contoh|lorem)\b/i');
});

test('demo seeder is idempotent across repeated runs', function () {
    [$company] = seedDemoItgcAuditFixtures();

    runDemoItgcAuditSeeder();
    $first = ItgcAuditPackage::query()->sole();

    runDemoItgcAuditSeeder();
    $second = ItgcAuditPackage::query()->sole();

    expect(ItgcAuditPackage::query()->count())->toBe(1)
        ->and($second->id)->toBe($first->id)
        ->and($second->ulid)->toBe($first->ulid)
        ->and($second->package_code)->toBe($first->package_code)
        ->and($second->manifest_sha256)->toBe($first->manifest_sha256)
        ->and(Storage::disk(ExportStorage::privateDiskName())
            ->files('itgc-audit/' . $company->id))->toHaveCount(1);
});

test('demo seeder does nothing in production', function () {
    seedDemoItgcAuditFixtures();

    $originalEnvironment = app()->environment();
    app()['env'] = 'production';

    try {
        runDemoItgcAuditSeeder();
    } finally {
        app()['env'] = $originalEnvironment;
    }

    expect(ItgcAuditPackage::query()->count())->toBe(0)
        ->and(Storage::disk(ExportStorage::privateDiskName())
            ->allFiles('itgc-audit'))->toBe([]);
});
