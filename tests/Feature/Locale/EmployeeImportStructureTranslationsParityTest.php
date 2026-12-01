<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, string>
 */
function employeeImportStructureTranslations(string $file): array
{
    $decoded = json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);

    return $decoded['employee_import_structure'] ?? [];
}

test('employee import structure keys exist in both locales', function () {
    $en = employeeImportStructureTranslations('en.json');
    $id = employeeImportStructureTranslations('id.json');

    expect($en)->not->toBeEmpty();
    expect(array_diff(array_keys($en), array_keys($id)))->toBe([]);
    expect(array_diff(array_keys($id), array_keys($en)))->toBe([]);
});

test('employee import structure placeholders match across locales', function () {
    $en = employeeImportStructureTranslations('en.json');
    $id = employeeImportStructureTranslations('id.json');

    $placeholders = [
        'ok_description' => '{rows}',
        'issues_title' => '{count}',
        'error_validation' => '{message}',
        'issue_row' => '{row}',
        'issue_column' => '{column}',
        'limits_issues_truncated' => '{count}',
    ];

    foreach ($placeholders as $key => $placeholder) {
        expect($en[$key])->toContain($placeholder)
            ->and($id[$key])->toContain($placeholder);
    }
});

test('employee import structure values are non-empty strings', function () {
    foreach (['en.json', 'id.json'] as $file) {
        foreach (employeeImportStructureTranslations($file) as $key => $value) {
            expect($value)->toBeString()
                ->and(trim($value))->not->toBe('', "{$file} employee_import_structure.{$key} is empty");
        }
    }
});
