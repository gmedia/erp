<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\DataMigration\MigrationTemplateExporter;
use App\Services\DataMigration\SpreadsheetStreamReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('data-migration');

/**
 * @return array{company: Company, branch: Branch, user: User}
 */
function cutoverBundleWorld(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, ['data_migration']);

    return ['company' => $company, 'branch' => $branch, 'user' => $user];
}

/**
 * @param  array<string, mixed>  $query
 */
function cutoverBundleGet(string $source, array $query = []): TestResponse
{
    $suffix = $query === [] ? '' : '?' . http_build_query($query);

    return get("/api/data-migration/templates/{$source}/bundle{$suffix}", [
        'Accept' => 'application/json',
    ]);
}

function cutoverBundleTempFile(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'migration-bundle-test-');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate bundle test temp file.');
    }

    file_put_contents($path, $bytes);

    return $path;
}

/**
 * @return array<string, string>
 */
function cutoverBundleEntries(string $bytes): array
{
    $path = cutoverBundleTempFile($bytes);
    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        @unlink($path);

        throw new RuntimeException('Unable to open bundle test archive.');
    }

    try {
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);

            if ($name === false) {
                continue;
            }

            $content = $zip->getFromName($name);
            $entries[$name] = $content === false ? '' : $content;
        }

        return $entries;
    } finally {
        $zip->close();
        @unlink($path);
    }
}

/**
 * @return array{0: list<string>, 1: list<array{cells: list<mixed>}>}
 */
function cutoverBundleParseEntry(string $bytes, string $entryName): array
{
    $path = cutoverBundleTempFile($bytes);
    $reader = app(SpreadsheetStreamReader::class);

    try {
        $headers = $reader->readHeaders($path, $entryName);
        $rows = iterator_to_array($reader->streamRows($path, $entryName));

        return [$headers, $rows];
    } finally {
        @unlink($path);
    }
}

it('serves the bundle route without shadowing and includes ordered templates and README', function () {
    ['user' => $user] = cutoverBundleWorld();
    Sanctum::actingAs($user);

    $response = cutoverBundleGet('accurate');
    $response->assertOk();

    $zipPath = $response->baseResponse->getFile()->getPathname();
    $bytes = $response->streamedContent();

    expect($response->headers->get('Content-Type'))->toBe('application/zip')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toContain('cutover-accurate-bundle-csv.zip')
        ->and(file_exists($zipPath))->toBeFalse();

    $entries = cutoverBundleEntries((string) $bytes);
    $expected = [];

    foreach (MigrationPresetRegistry::ENTITY_TYPES as $index => $entityType) {
        $expected[] = sprintf('%02d-%s.csv', $index + 1, $entityType);
    }

    $expected[] = MigrationTemplateExporter::BUNDLE_README;
    $actual = array_keys($entries);
    sort($expected);
    sort($actual);

    expect($actual)->toBe($expected)
        ->and($entries)->toHaveKey('04-gl_opening_balances.csv')
        ->and($entries[MigrationTemplateExporter::BUNDLE_README])->toContain('GD-UTAMA')
        ->and($entries[MigrationTemplateExporter::BUNDLE_README])->toContain('branch_code')
        ->and($entries[MigrationTemplateExporter::BUNDLE_README])->toContain('ulid');
});

it('exports CSV and XLSX bundles with header-only defaults and optional sample rows', function () {
    ['user' => $user] = cutoverBundleWorld();
    Sanctum::actingAs($user);

    $registry = app(MigrationPresetRegistry::class);
    $expectedHeaders = $registry->catalog()['presets']['accurate']['customers']['template_headers'];

    foreach (MigrationTemplateExporter::FORMATS as $format) {
        foreach ([[], ['sample' => 0]] as $query) {
            $response = cutoverBundleGet('accurate', ['format' => $format, ...$query]);
            $response->assertOk();

            $entries = cutoverBundleEntries((string) $response->streamedContent());
            $entryName = "01-customers.{$format}";

            expect($entries)->toHaveKey($entryName);

            [$headers, $rows] = cutoverBundleParseEntry($entries[$entryName], $entryName);

            expect($headers)->toBe($expectedHeaders)
                ->and($rows)->toBe([]);
        }

        $sampled = cutoverBundleGet('accurate', ['format' => $format, 'sample' => 1]);
        $sampled->assertOk();

        $entries = cutoverBundleEntries((string) $sampled->streamedContent());
        $customerEntry = "01-customers.{$format}";
        $inventoryEntry = "07-opening_inventory.{$format}";

        expect($entries)->toHaveKey($customerEntry)
            ->and($entries)->toHaveKey($inventoryEntry);

        [$customerHeaders, $customerRows] = cutoverBundleParseEntry(
            $entries[$customerEntry],
            $customerEntry,
        );
        [$inventoryHeaders, $inventoryRows] = cutoverBundleParseEntry(
            $entries[$inventoryEntry],
            $inventoryEntry,
        );

        expect($customerHeaders)->toBe($expectedHeaders)
            ->and($customerRows)->toHaveCount(1)
            ->and($customerRows[0]['cells'])->toContain('CUST-0001')
            ->and($inventoryHeaders)->toBe(
                $registry->catalog()['presets']['accurate']['opening_inventory']['template_headers'],
            )
            ->and($inventoryRows)->toHaveCount(1)
            ->and($inventoryRows[0]['cells'])->toContain('GD-UTAMA');
    }
});

it('validates bundle parameters and enforces data_migration permission', function () {
    $world = cutoverBundleWorld();
    Sanctum::actingAs($world['user']);

    getJson('/api/data-migration/templates/unknown/bundle')
        ->assertStatus(422)
        ->assertJsonValidationErrors('source_system');
    getJson('/api/data-migration/templates/accurate/bundle?format=pdf')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');
    getJson('/api/data-migration/templates/accurate/bundle?format=')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');
    getJson('/api/data-migration/templates/accurate/bundle?sample=maybe')
        ->assertStatus(422)
        ->assertJsonValidationErrors('sample');
    getJson('/api/data-migration/templates/accurate/bundle')->assertOk();

    $noPermission = CreatesBranchScopedUser::make($world['branch']->id, []);
    Sanctum::actingAs($noPermission);

    getJson('/api/data-migration/templates/accurate/bundle')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});

it('requires data_migration permission for references', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, []);
    Sanctum::actingAs($user);

    getJson('/api/data-migration/references')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});

it('lists scoped references with company isolation and nullable warehouse codes', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $allowedBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    $allowedWarehouse = Warehouse::factory()->create([
        'branch_id' => $allowedBranch->id,
        'code' => 'GD-UTAMA',
    ]);
    $nullableWarehouse = Warehouse::factory()->create([
        'branch_id' => $allowedBranch->id,
        'code' => null,
    ]);
    Warehouse::factory()->create(['branch_id' => $otherBranch->id, 'code' => 'GD-LAIN']);

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    Warehouse::factory()->create(['branch_id' => $foreignBranch->id, 'code' => 'GD-ASING']);

    $user = CreatesBranchScopedUser::make($allowedBranch->id, ['data_migration']);
    Sanctum::actingAs($user);

    $response = getJson('/api/data-migration/references');
    $response->assertOk();

    expect($response->json('data'))->toBe([
        'branches' => [
            [
                'id' => $allowedBranch->id,
                'ulid' => $allowedBranch->ulid,
                'name' => $allowedBranch->name,
            ],
        ],
        'warehouses' => [
            [
                'id' => $allowedWarehouse->id,
                'ulid' => $allowedWarehouse->ulid,
                'code' => 'GD-UTAMA',
                'name' => $allowedWarehouse->name,
                'branch_id' => $allowedBranch->id,
            ],
            [
                'id' => $nullableWarehouse->id,
                'ulid' => $nullableWarehouse->ulid,
                'code' => null,
                'name' => $nullableWarehouse->name,
                'branch_id' => $allowedBranch->id,
            ],
        ],
    ]);
});

it('lists all company references for a view_all_branches user without leaking other companies', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $firstBranch = Branch::factory()->create(['company_id' => $company->id]);
    $secondBranch = Branch::factory()->create(['company_id' => $company->id]);
    $firstWarehouse = Warehouse::factory()->create(['branch_id' => $firstBranch->id]);
    $secondWarehouse = Warehouse::factory()->create(['branch_id' => $secondBranch->id]);

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    Warehouse::factory()->create(['branch_id' => $foreignBranch->id]);

    $user = CreatesBranchScopedUser::make(
        $firstBranch->id,
        ['data_migration', 'view_all_branches'],
    );
    Sanctum::actingAs($user);

    $response = getJson('/api/data-migration/references');
    $response->assertOk();

    $branchIds = array_column($response->json('data.branches'), 'id');
    $warehouseIds = array_column($response->json('data.warehouses'), 'id');

    expect($branchIds)->toBe([$firstBranch->id, $secondBranch->id])
        ->and($warehouseIds)->toBe([$firstWarehouse->id, $secondWarehouse->id]);
});

it('returns empty reference collections when no branch is allowed', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    Warehouse::factory()->create(['branch_id' => $branch->id]);

    $user = CreatesBranchScopedUser::make($branch->id, ['data_migration']);
    Employment::query()
        ->where('employee_id', $user->employee?->id)
        ->update(['is_current' => false]);

    Sanctum::actingAs($user);

    getJson('/api/data-migration/references')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'branches' => [],
                'warehouses' => [],
            ],
        ]);
});
