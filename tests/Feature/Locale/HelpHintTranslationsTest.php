<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, mixed>
 */
function helpHintLocaleJson(string $file): array
{
    return json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $node
 * @return array<int, string>
 */
function helpHintLeafKeys(array $node, string $prefix = ''): array
{
    $keys = [];

    foreach ($node as $key => $value) {
        $path = $prefix === '' ? $key : "{$prefix}.{$key}";

        if (is_array($value)) {
            $keys = [...$keys, ...helpHintLeafKeys($value, $path)];
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

test('help hint translations have identical keys in english and indonesian', function () {
    $en = helpHintLocaleJson('en.json')['help'] ?? [];
    $id = helpHintLocaleJson('id.json')['help'] ?? [];

    expect($en)->not->toBeEmpty()
        ->and($id)->not->toBeEmpty()
        ->and(array_diff(helpHintLeafKeys($en), helpHintLeafKeys($id)))->toBe([])
        ->and(array_diff(helpHintLeafKeys($id), helpHintLeafKeys($en)))->toBe([]);
});

test('every help hint has a label and a description', function () {
    $help = helpHintLocaleJson('en.json')['help'] ?? [];
    unset($help['aria_label']);

    $terms = 0;

    foreach ($help as $group) {
        foreach ($group as $term) {
            $terms++;

            expect($term['label'] ?? '')->toBeString()->not->toBe('')
                ->and($term['description'] ?? '')->toBeString()->not->toBe('');
        }
    }

    expect($terms)->toBeGreaterThanOrEqual(15);
});

test('english help hints keep the original accounting labels', function () {
    $help = helpHintLocaleJson('en.json')['help'];

    expect($help['journal']['reference']['label'])->toBe('Reference')
        ->and($help['account']['normal_balance']['label'])->toBe('Normal Balance')
        ->and($help['report_config']['formula']['label'])->toBe('Formula')
        ->and($help['report']['general_ledger']['label'])->toBe('General Ledger');
});
