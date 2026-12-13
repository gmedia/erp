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
