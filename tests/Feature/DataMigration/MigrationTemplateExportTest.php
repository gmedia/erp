<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\DataMigration\MigrationTemplateExporter;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Services\DataMigration\SpreadsheetStreamReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('data-migration');

/**
 * @param  list<string>  $permissions
 * @return array{company: Company, branch: Branch, user: User}
 */
function migrationTemplateExportWorld(array $permissions = ['data_migration']): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, $permissions);

    return ['company' => $company, 'branch' => $branch, 'user' => $user];
}

/**
 * @param  array<string, mixed>  $query
 */
function migrationTemplateExportGet(string $source, string $entity, array $query = []): TestResponse
{
    $suffix = $query === [] ? '' : '?' . http_build_query($query);

    return get("/api/data-migration/templates/{$source}/{$entity}{$suffix}", [
        'Accept' => 'application/json',
    ]);
}

function migrationTemplateExportTempFile(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'migration-template-');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate template test temp file.');
    }

    file_put_contents($path, $bytes);

    return $path;
}

it('exports CSV and XLSX templates for every source system and entity type', function () {
    ['user' => $user] = migrationTemplateExportWorld();
    Sanctum::actingAs($user);

    foreach (MigrationPresetRegistry::SOURCE_SYSTEMS as $source) {
        foreach (MigrationPresetRegistry::ENTITY_TYPES as $entity) {
            foreach (MigrationTemplateExporter::FORMATS as $format) {
                $response = migrationTemplateExportGet($source, $entity, ['format' => $format]);

                $response->assertOk();

                expect($response->headers->get('Content-Type'))
                    ->toBe(MigrationTemplateExporter::CONTENT_TYPES[$format])
                    ->and($response->headers->get('Content-Disposition'))
                    ->toBe('attachment; filename="cutover-' . $source . '-' . $entity . '.' . $format . '"')
                    ->and($response->headers->get('X-Content-Type-Options'))
                    ->toBe('nosniff')
                    ->and($response->headers->get('Cache-Control'))
                    ->toContain('no-store')
                    ->and($response->getContent())
                    ->toBeString()
                    ->not->toBe('');
            }
        }
    }

    $default = migrationTemplateExportGet('accurate', 'customers');
    $default->assertOk();

    expect($default->headers->get('Content-Type'))
        ->toBe(MigrationTemplateExporter::CONTENT_TYPES['csv'])
        ->and($default->headers->get('Content-Disposition'))
        ->toBe('attachment; filename="cutover-accurate-customers.csv"');
});

it('round-trips sample CSV and XLSX templates through the stream reader and auto-map', function () {
    ['user' => $user] = migrationTemplateExportWorld();
    Sanctum::actingAs($user);

    $registry = app(MigrationPresetRegistry::class);
    $reader = app(SpreadsheetStreamReader::class);
    $catalog = $registry->catalog();

    foreach (MigrationPresetRegistry::SOURCE_SYSTEMS as $source) {
        foreach (MigrationPresetRegistry::ENTITY_TYPES as $entity) {
            $expectedHeaders = $catalog['presets'][$source][$entity]['template_headers'];
            $requiredFields = $registry->requiredFields($entity);

            foreach (MigrationTemplateExporter::FORMATS as $format) {
                $response = migrationTemplateExportGet($source, $entity, [
                    'format' => $format,
                    'sample' => 1,
                ]);
                $response->assertOk();

                $path = migrationTemplateExportTempFile((string) $response->getContent());

                try {
                    $headers = $reader->readHeaders($path, "template.{$format}");
                    expect($headers)->toBe($expectedHeaders);

                    $mapping = $registry->autoMapHeaders($headers, $source, $entity);
                    expect($mapping['missing_required_fields'])->toBe([])
                        ->and($mapping['unmapped_headers'])->toBe([]);

                    $rows = iterator_to_array($reader->streamRows($path, "template.{$format}"));
                    expect($rows)->toHaveCount(1);

                    $cells = $rows[0]['cells'];

                    foreach ($requiredFields as $field) {
                        $header = $mapping['mapping'][$field] ?? null;
                        $index = $header === null
                            ? false
                            : array_search($header, $expectedHeaders, true);

                        expect($index)->not->toBeFalse();

                        $value = $cells[(int) $index] ?? null;
                        expect($value === null ? '' : trim((string) $value))->not->toBe('');
                    }

                    $branchHeader = $mapping['mapping']['branch_code'] ?? null;

                    if ($branchHeader !== null) {
                        $branchIndex = array_search($branchHeader, $expectedHeaders, true);
                        expect($branchIndex)->not->toBeFalse();

                        $branchValue = $cells[(int) $branchIndex] ?? null;
                        expect($branchValue === null ? '' : trim((string) $branchValue))->toBe('');
                    }

                    $sampleText = implode(' ', array_map(
                        static fn (mixed $cell): string => is_scalar($cell) ? (string) $cell : '',
                        $cells,
                    ));
                    expect($sampleText)->not->toMatch('/\b(dummy|sample|test|contoh|lorem)\b/i');
                } finally {
                    @unlink($path);
                }
            }
        }
    }
});

it('exports header-only CSV and XLSX templates by default', function () {
    ['user' => $user] = migrationTemplateExportWorld();
    Sanctum::actingAs($user);

    $registry = app(MigrationPresetRegistry::class);
    $reader = app(SpreadsheetStreamReader::class);
    $expectedHeaders = $registry->catalog()['presets']['accurate']['customers']['template_headers'];

    foreach (MigrationTemplateExporter::FORMATS as $format) {
        $response = migrationTemplateExportGet('accurate', 'customers', ['format' => $format]);
        $response->assertOk();

        $path = migrationTemplateExportTempFile((string) $response->getContent());

        try {
            expect($reader->readHeaders($path, "template.{$format}"))->toBe($expectedHeaders)
                ->and(iterator_to_array($reader->streamRows($path, "template.{$format}")))->toBe([]);
        } finally {
            @unlink($path);
        }
    }
});

it('preserves identifier strings and leading zeros in XLSX templates', function () {
    ['user' => $user] = migrationTemplateExportWorld();
    Sanctum::actingAs($user);

    $response = migrationTemplateExportGet('accurate', 'customers', [
        'format' => 'xlsx',
        'sample' => 1,
    ]);
    $response->assertOk();

    $path = migrationTemplateExportTempFile((string) $response->getContent());

    try {
        $spreadsheet = (new XlsxReader)->load($path);

        try {
            $sheet = $spreadsheet->getActiveSheet();
            $headers = $sheet->rangeToArray(
                'A1:' . $sheet->getHighestColumn() . '1',
                null,
                false,
                false,
            )[0];

            $phoneIndex = array_search('Telepon', $headers, true);
            $taxIndex = array_search('NPWP', $headers, true);
            $customerCodeIndex = array_search('Kode Pelanggan', $headers, true);

            expect($phoneIndex)->not->toBeFalse()
                ->and($taxIndex)->not->toBeFalse()
                ->and($customerCodeIndex)->not->toBeFalse();

            $phoneCell = $sheet->getCell(Coordinate::stringFromColumnIndex((int) $phoneIndex + 1) . '2');
            $taxCell = $sheet->getCell(Coordinate::stringFromColumnIndex((int) $taxIndex + 1) . '2');
            $customerCodeCell = $sheet->getCell(Coordinate::stringFromColumnIndex((int) $customerCodeIndex + 1) . '2');

            expect($phoneCell->getValue())->toBe('081234567890')
                ->and($phoneCell->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($taxCell->getValue())->toBe('01.234.567.8-901.000')
                ->and($taxCell->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($customerCodeCell->getValue())->toBe('CUST-0001')
                ->and($customerCodeCell->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getFreezePane())->toBe('A2')
                ->and($sheet->getStyle('A1')->getFont()->getBold())->toBeTrue();
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    } finally {
        @unlink($path);
    }
});

it('neutralizes formula injection in CSV and XLSX output while preserving signed numbers', function () {
    $exporter = app(MigrationTemplateExporter::class);
    $formula = "=CMD|' /C calc'!A0";
    $plus = '+1+1';
    $at = '@SUM(A1:A2)';
    $negative = '-250000.00';

    expect(SpreadsheetArchiveGuard::sanitizeCellString($formula))->toBe("'" . $formula)
        ->and(SpreadsheetArchiveGuard::sanitizeCellString($negative))->toBe($negative);

    $csv = $exporter->renderCsv(
        ['name', 'email', 'address', 'credit_limit'],
        [[$formula, $plus, $at, $negative]],
    );
    $csvPath = migrationTemplateExportTempFile($csv);

    try {
        $rows = iterator_to_array(
            app(SpreadsheetStreamReader::class)->streamRows($csvPath, 'formula.csv'),
        );

        expect($rows[0]['cells'])->toBe([
            "'" . $formula,
            "'" . $plus,
            "'" . $at,
            $negative,
        ]);
    } finally {
        @unlink($csvPath);
    }

    $xlsx = $exporter->renderXlsx(
        ['name', 'email', 'address', 'credit_limit'],
        [[$formula, $plus, $at, $negative]],
    );
    $xlsxPath = migrationTemplateExportTempFile($xlsx);

    try {
        $spreadsheet = (new XlsxReader)->load($xlsxPath);

        try {
            $sheet = $spreadsheet->getActiveSheet();

            expect($sheet->getCell('A2')->getValue())->toBe("'" . $formula)
                ->and($sheet->getCell('A2')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell('B2')->getValue())->toBe("'" . $plus)
                ->and($sheet->getCell('B2')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell('C2')->getValue())->toBe("'" . $at)
                ->and($sheet->getCell('C2')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell('D2')->getValue())->toBe($negative);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    } finally {
        @unlink($xlsxPath);
    }
});

it('validates template parameters and enforces data_migration permission', function () {
    $world = migrationTemplateExportWorld();
    Sanctum::actingAs($world['user']);

    getJson('/api/data-migration/templates/accurate/customers?format=pdf')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');
    getJson('/api/data-migration/templates/accurate/customers?format=')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');
    getJson('/api/data-migration/templates/accurate/customers?format=csv&sample=maybe')
        ->assertStatus(422)
        ->assertJsonValidationErrors('sample');
    getJson('/api/data-migration/templates/unknown/customers?format=csv')
        ->assertStatus(422)
        ->assertJsonValidationErrors('source_system');
    getJson('/api/data-migration/templates/accurate/unknown?format=csv')
        ->assertStatus(422)
        ->assertJsonValidationErrors('entity_type');
    getJson('/api/data-migration/templates/accurate/customers?format=csv&sample=1')
        ->assertOk();

    $noPermission = CreatesBranchScopedUser::make($world['branch']->id, []);
    Sanctum::actingAs($noPermission);

    getJson('/api/data-migration/templates/accurate/customers?format=csv')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});
