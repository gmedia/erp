<?php

use App\Assistant\AssistantSettings;
use App\Http\Requests\AdminSettingRequest;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('admin-settings');

/**
 * Issue #676. Sengaja TIDAK menjalankan SettingSampleDataSeeder / AuthenticationSettingSeeder:
 * production tidak menjalankan seeder itu, dan test lain yang selalu men-seed menutupi bug ini.
 */
function runEnsureAdminSettingKeysMigration(): void
{
    $migration = require database_path('migrations/2026_11_30_000000_ensure_admin_setting_keys_exist.php');
    $migration->up();
}

/**
 * Key yang benar-benar ditulis AdminSettingController::update.
 *
 * @return list<string>
 */
function persistedAdminSettingKeys(): array
{
    // Token chunk upload (#835) dan input non-setting tidak disimpan sebagai key settings.
    // Grup assistant punya migrasi sendiri (2026_12_05_000100) dan diuji terpisah.
    $skip = [
        'company_logo', 'company_logo_svg', 'logo_upload_id', 'test_email',
        AssistantSettings::API_KEY_CLEAR, 'mail_password_clear',
        ...AssistantSettings::keys(),
    ];

    return array_values(array_diff(array_keys((new AdminSettingRequest)->rules()), $skip));
}

/**
 * Key Pengaturan Admin yang sebelum issue #676 hanya dibuat oleh seeder (tidak oleh migrasi).
 *
 * @return list<string>
 */
function seederOnlyAdminSettingKeys(): array
{
    return [
        'company_name', 'company_address', 'company_phone', 'company_email',
        'currency', 'date_format', 'number_format_decimal', 'number_format_thousand',
        'social_login_enabled', 'social_login_jit_provisioning', 'social_login_auto_link_by_email',
        'social_login_allow_personal', 'password_login_enabled',
        'social_login_allowed_domains', 'social_login_allowed_tenants',
        'security_log_retention_days', 'security_log_failed_login_threshold',
        'security_log_failed_login_window_minutes',
    ];
}

test('setelah migrasi, semua key yang disimpan form Pengaturan Admin ada di tabel settings', function () {
    // Keadaan production: migrasi lain sudah membuat key mail_*, theme_preset, system_health_*,
    // dsb. Yang hilang hanya key yang selama ini dibuat seeder; hapus semuanya agar terbukti
    // migrasi ini menutup seluruh celah.
    Setting::query()->whereIn('key', seederOnlyAdminSettingKeys())->delete();

    runEnsureAdminSettingKeysMigration();

    $missing = array_values(array_filter(
        persistedAdminSettingKeys(),
        fn (string $key): bool => ! Setting::query()->where('key', $key)->exists(),
    ));

    expect($missing)->toBe([]);
});

test('setelah migrasi grup assistant, seluruh kunci assistant tersedia tanpa seeder', function () {
    $migration = require database_path('migrations/2026_12_05_000100_add_assistant_settings.php');
    $migration->up();

    $missing = array_values(array_filter(
        AssistantSettings::keys(),
        fn (string $key): bool => ! Setting::query()->where('key', $key)->exists(),
    ));

    expect($missing)->toBe([]);
});

test('Pengaturan Admin dapat disimpan pada instalasi tanpa seeder data demo', function () {
    Setting::query()->whereIn('key', ['company_name', 'company_address', 'currency', 'social_login_enabled'])->delete();
    runEnsureAdminSettingKeysMigration();

    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

    $this->putJson('/api/admin-settings', [
        'company_name' => 'PT Contoh',
        'theme_preset' => 'blue',
    ])->assertOk();

    expect(Setting::get('company_name'))->toBe('PT Contoh')
        ->and(Setting::get('theme_preset'))->toBe('blue');
});

test('nilai awal mengikuti default yang dipakai aplikasi', function () {
    Setting::query()->whereIn('key', seederOnlyAdminSettingKeys())->delete();

    runEnsureAdminSettingKeysMigration();

    expect(Setting::get('company_name'))->toBe(config('app.name'))
        ->and(Setting::get('currency'))->toBe('IDR')
        ->and(Setting::get('date_format'))->toBe('d/m/Y')
        ->and(Setting::get('number_format_decimal'))->toBe(',')
        ->and(Setting::get('number_format_thousand'))->toBe('.')
        ->and(Setting::get('password_login_enabled'))->toBeTrue()
        ->and(Setting::get('social_login_allowed_domains'))->toBe([]);
});

test('migrasi idempoten dan tidak menimpa nilai yang sudah ada', function () {
    Setting::query()->where('key', 'company_name')->delete();
    Setting::query()->create(['group' => 'general', 'key' => 'company_name', 'value' => 'PT Sudah Ada', 'type' => 'string']);

    runEnsureAdminSettingKeysMigration();
    runEnsureAdminSettingKeysMigration();

    expect(Setting::get('company_name'))->toBe('PT Sudah Ada')
        ->and(Setting::query()->where('key', 'company_name')->count())->toBe(1);
});
