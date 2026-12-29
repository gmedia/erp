<?php

use App\Support\I18n\LocaleCatalog;
use Illuminate\Support\Facades\App;

uses()->group('locale');

/**
 * Guard Issue #1364: kunci terjemahan dipecah ke `lang/{locale}/<module>.json`.
 * Test ini mengunci tiga hal: paritas en/id, tidak ada duplikasi antar berkas,
 * dan setiap berkas modul berisi JSON datar dengan kunci bertitik.
 */
test('union of en and id translation keys is identical', function () {
    $en = array_keys(translationsAll('en'));
    $id = array_keys(translationsAll('id'));

    sort($en);
    sort($id);

    expect($en)->toBe($id);
});

test('no translation key is defined in more than one file per locale', function () {
    foreach (['en', 'id'] as $locale) {
        $seen = [];

        foreach (LocaleCatalog::files($locale) as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

            foreach (array_keys($decoded) as $key) {
                expect(array_key_exists($key, $seen))
                    ->toBeFalse("duplicate key [{$key}] in [{$file}] for locale [{$locale}]");

                $seen[$key] = true;
            }
        }
    }
});

test('every modular translation file is flat dotted-key json', function () {
    foreach (['en', 'id'] as $locale) {
        foreach (LocaleCatalog::moduleFiles($locale) as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

            expect($decoded)->toBeArray("{$file} must decode to an object");

            foreach ($decoded as $key => $value) {
                expect(is_string($key) && str_contains($key, '.'))
                    ->toBeTrue("[{$file}] key [{$key}] must be a dotted key");
                expect(is_array($value))
                    ->toBeFalse("[{$file}] key [{$key}] must hold a string, not an object");
            }
        }
    }
});

test('__() resolves a modular key from its module file in both locales', function () {
    $locale = App::getLocale();

    App::setLocale('en');
    expect(__('fx.action.delete'))->toBe('Delete');

    App::setLocale('id');
    expect(__('fx.action.delete'))->toBe('Hapus');

    App::setLocale($locale);
});

test('translation keys read by installed Android apps stay available', function () {
    // APK membawa bundel web lama tetapi mengambil terjemahan dari server. Kunci ini tidak dipakai web terbaru,
    // tetapi masih dibaca APK versionCode 33 ke bawah; tanpa kunci ini tombolnya menampilkan kode mentah.
    $keys = [
        'accounting_books.ui.add_book',
        'accounting_books.ui.column_actions',
        'accounting_books.ui.delete',
        'accounting_books.ui.edit',
        'anomaly_alert.ui.filter.reset',
        'assistant.status.remaining_tokens',
        'emeterai.ui.new_stamp',
        'leases.ui.action.actions',
        'leases.ui.column.actions',
        'leases.ui.filter.reset',
        'leases.ui.loading',
        'leases.ui.new_contract',
        'page.customer_down_payments.create',
        'page.customer_down_payments.reset_filters',
        'page.kontrabon.create',
        'page.kontrabon.reset_filters',
        'page.post_dated_checks.create',
        'page.post_dated_checks.reset_filters',
        'snap_bi.ui.actions',
        'snap_bi.ui.column_actions',
    ];

    foreach (['en', 'id'] as $locale) {
        expect(array_diff($keys, array_keys(translationsAll($locale))))->toBe([], "locale [{$locale}]");
        expect(data_get(translationsAll($locale), 'page.general_ledger.column_credit'))->toBeString();
    }
});
