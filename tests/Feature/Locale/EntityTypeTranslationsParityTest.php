<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, string>
 */
function localeEntityTypeTranslations(string $file): array
{
    $decoded = json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);

    return $decoded['entity_type'] ?? [];
}

test('entity type translation keys exist in both english and indonesian locales', function () {
    $en = localeEntityTypeTranslations('en.json');
    $id = localeEntityTypeTranslations('id.json');

    expect($en)->not->toBeEmpty();
    expect(array_diff(array_keys($en), array_keys($id)))->toBe([]);
    expect(array_diff(array_keys($id), array_keys($en)))->toBe([]);
});

test('english entity type translations keep the original english labels', function () {
    $en = localeEntityTypeTranslations('en.json');

    expect($en['asset'])->toBe('Asset')
        ->and($en['purchase_order'])->toBe('Purchase Order')
        ->and($en['purchase_request'])->toBe('Purchase Request')
        ->and($en['vehicle_loan'])->toBe('Vehicle Loan');
});

test('indonesian entity type translations keep the agreed labels', function () {
    $id = localeEntityTypeTranslations('id.json');

    expect($id['asset'])->toBe('Aset')
        ->and($id['purchase_order'])->toBe('Pesanan Pembelian')
        ->and($id['purchase_request'])->toBe('Permintaan Pembelian')
        ->and($id['vehicle_loan'])->toBe('Peminjaman Kendaraan');
});

test('entity type translation values are non-empty strings', function () {
    foreach (['en.json', 'id.json'] as $file) {
        foreach (localeEntityTypeTranslations($file) as $key => $value) {
            expect($value)->toBeString()->and(trim($value))->not->toBe('', "{$file} entity_type.{$key} is empty");
        }
    }
});
