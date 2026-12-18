<?php

use App\Support\I18n\LocaleCatalog;
use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, string> menu name => display_name, dari MenuSeeder
 */
function seededMenuDisplayNames(): array
{
    $sources = [base_path('database/seeders/MenuSeeder.php')];
    $moduleFiles = array_values(array_filter(glob(base_path('database/seeders/menus/*.php')) ?: [], 'is_file'));
    sort($moduleFiles);
    $source = collect([...$sources, ...$moduleFiles])->map(fn (string $file) => File::get($file))->implode("\n");

    preg_match_all(
        "/'name'\\s*=>\\s*'([^']+)',\\s*'display_name'\\s*=>\\s*'([^']+)'/",
        $source,
        $matches,
        PREG_SET_ORDER,
    );

    $menus = [];
    foreach ($matches as $match) {
        $menus[$match[1]] = $match[2];
    }

    return $menus;
}

/**
 * @return array<string, string>
 */
function localeMenuTranslations(string $file): array
{
    $decoded = LocaleCatalog::load(basename($file, '.json'));
    $menus = is_array($decoded['menu'] ?? null) ? $decoded['menu'] : [];

    foreach ($decoded as $key => $value) {
        if (is_string($key) && str_starts_with($key, 'menu.') && is_string($value)) {
            $menus[substr($key, 5)] = $value;
        }
    }

    return $menus;
}

test('english menu translations match seeded menu display names exactly', function () {
    $seeded = seededMenuDisplayNames();
    $en = localeMenuTranslations('en.json');

    expect($seeded)->not->toBeEmpty();

    $mismatches = [];
    foreach ($seeded as $name => $displayName) {
        if (! array_key_exists($name, $en)) {
            $mismatches[] = "missing en key: {$name}";

            continue;
        }

        if ($en[$name] !== $displayName) {
            $mismatches[] = "{$name}: en=\"{$en[$name]}\" seeder=\"{$displayName}\"";
        }
    }

    expect($mismatches)->toBe([]);
});

test('every english menu translation key has a seeded menu', function () {
    $seeded = seededMenuDisplayNames();
    $en = localeMenuTranslations('en.json');

    expect(array_diff(array_keys($en), array_keys($seeded)))->toBe([]);
});

test('every menu translation key exists in indonesian locale', function () {
    $en = localeMenuTranslations('en.json');
    $id = localeMenuTranslations('id.json');

    expect(array_diff(array_keys($en), array_keys($id)))->toBe([]);
    expect(array_diff(array_keys($id), array_keys($en)))->toBe([]);
});

test('asset and inventory stocktake variance menus have distinct indonesian labels', function () {
    $en = localeMenuTranslations('en.json');
    $id = localeMenuTranslations('id.json');

    // Teks English tidak berubah dari main.
    expect($en['stocktake_variance_report'])->toBe('Stocktake Variance')
        ->and($en['inventory_stocktake_variance_report'])->toBe('Inventory Stocktake Variance');

    // Label id dibedakan agar tidak ganda di sidebar (aset vs persediaan).
    expect($id['stocktake_variance_report'])->toBe('Selisih Stok Opname Aset')
        ->and($id['inventory_stocktake_variance_report'])->toBe('Selisih Stok Opname Persediaan')
        ->and($id['stocktake_variance_report'])->not->toBe($id['inventory_stocktake_variance_report']);
});

test('accounts payable menu labels use the standard indonesian term utang', function () {
    $id = localeMenuTranslations('id.json');

    expect($id['ap_aging_report'])->toBe('Laporan Umur Utang')
        ->and($id['ap_outstanding_report'])->toBe('Laporan Utang Belum Lunas')
        ->and($id['ap_payment'])->toBe('Pembayaran Utang')
        ->and($id['ap_payment_history_report'])->toBe('Riwayat Pembayaran Utang');
});
