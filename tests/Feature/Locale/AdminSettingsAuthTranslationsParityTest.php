<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, mixed>
 */
function localeAdminAuthJson(string $file): array
{
    return json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);
}

function localeAdminAuthValue(array $locale, string $dottedKey): ?string
{
    $node = $locale;

    foreach (explode('.', $dottedKey) as $segment) {
        if (! is_array($node) || ! array_key_exists($segment, $node)) {
            return null;
        }

        $node = $node[$segment];
    }

    return is_string($node) ? $node : null;
}

test('admin settings tabs and general keys exist in both locales', function () {
    $en = localeAdminAuthJson('en.json');
    $id = localeAdminAuthJson('id.json');

    expect(array_keys($en['admin']['tabs']))->toEqualCanonicalizing(array_keys($id['admin']['tabs']));
    expect(array_keys($en['admin']['general']))->toEqualCanonicalizing(array_keys($id['admin']['general']));

    $keys = [
        'admin.title',
        'admin.description',
        'admin.tabs.general',
        'admin.tabs.regional',
        'admin.tabs.smtp',
        'admin.tabs.authentication',
        'admin.tabs.accounting',
        'admin.tabs.security_logs',
        'admin.tabs.system_health',
        'admin.general.title',
        'admin.general.description',
        'admin.general.company_name',
        'admin.general.company_address',
        'admin.general.company_phone',
        'admin.general.company_email',
        'admin.general.company_logo',
        'auth.continue_with_google',
        'auth.continue_with_microsoft',
        'auth.or',
        'common.saved',
    ];

    foreach ($keys as $key) {
        expect(localeAdminAuthValue($en, $key))
            ->toBeString("en.{$key} must be a string")
            ->not->toBe('', "en.{$key} must not be empty")
            ->and(localeAdminAuthValue($id, $key))
            ->toBeString("id.{$key} must be a string")
            ->not->toBe('', "id.{$key} must not be empty");
    }
});

test('admin settings and login english labels keep the original text', function () {
    $en = localeAdminAuthJson('en.json');

    expect(localeAdminAuthValue($en, 'admin.title'))->toBe('Admin Settings')
        ->and(localeAdminAuthValue($en, 'admin.general.title'))->toBe('General Settings')
        ->and(localeAdminAuthValue($en, 'admin.general.company_name'))->toBe('Company Name')
        ->and(localeAdminAuthValue($en, 'admin.general.company_address'))->toBe('Company Address')
        ->and(localeAdminAuthValue($en, 'admin.general.company_phone'))->toBe('Company Phone')
        ->and(localeAdminAuthValue($en, 'admin.general.company_email'))->toBe('Company Email')
        ->and(localeAdminAuthValue($en, 'admin.general.company_logo'))->toBe('Company Logo (SVG)')
        ->and(localeAdminAuthValue($en, 'admin.tabs.system_health'))->toBe('System Health')
        ->and(localeAdminAuthValue($en, 'auth.continue_with_google'))->toBe('Continue with Google')
        ->and(localeAdminAuthValue($en, 'auth.continue_with_microsoft'))->toBe('Continue with Microsoft')
        ->and(localeAdminAuthValue($en, 'auth.or'))->toBe('or')
        ->and(localeAdminAuthValue($en, 'common.saved'))->toBe('Saved');
});

test('admin settings and login labels are translated to indonesian', function () {
    $id = localeAdminAuthJson('id.json');

    expect(localeAdminAuthValue($id, 'admin.title'))->toBe('Pengaturan Admin')
        ->and(localeAdminAuthValue($id, 'admin.tabs.general'))->toBe('Umum')
        ->and(localeAdminAuthValue($id, 'admin.tabs.authentication'))->toBe('Autentikasi')
        ->and(localeAdminAuthValue($id, 'admin.tabs.accounting'))->toBe('Akuntansi')
        ->and(localeAdminAuthValue($id, 'admin.tabs.security_logs'))->toBe('Log Keamanan')
        ->and(localeAdminAuthValue($id, 'admin.tabs.system_health'))->toBe('Kesehatan Sistem')
        ->and(localeAdminAuthValue($id, 'admin.general.company_name'))->toBe('Nama Perusahaan')
        ->and(localeAdminAuthValue($id, 'admin.general.company_address'))->toBe('Alamat Perusahaan')
        ->and(localeAdminAuthValue($id, 'admin.general.company_phone'))->toBe('Telepon Perusahaan')
        ->and(localeAdminAuthValue($id, 'admin.general.company_email'))->toBe('Email Perusahaan')
        ->and(localeAdminAuthValue($id, 'admin.general.company_logo'))->toBe('Logo Perusahaan (SVG)')
        ->and(localeAdminAuthValue($id, 'auth.continue_with_google'))->toBe('Lanjutkan dengan Google')
        ->and(localeAdminAuthValue($id, 'auth.continue_with_microsoft'))->toBe('Lanjutkan dengan Microsoft')
        ->and(localeAdminAuthValue($id, 'auth.or'))->toBe('atau')
        ->and(localeAdminAuthValue($id, 'common.saved'))->toBe('Tersimpan');
});
