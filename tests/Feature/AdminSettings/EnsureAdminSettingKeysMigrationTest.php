<?php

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
    $skip = ['company_logo', 'company_logo_svg', 'test_email'];

    return array_values(array_diff(array_keys((new AdminSettingRequest)->rules()), $skip));
}

test('setelah migrasi, semua key yang disimpan form Pengaturan Admin ada di tabel settings', function () {
    Setting::query()->whereIn('key', persistedAdminSettingKeys())->delete();

    runEnsureAdminSettingKeysMigration();

    $missing = array_values(array_filter(
        persistedAdminSettingKeys(),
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

test('nilai awal tidak mengubah perilaku efektif', function () {
    Setting::query()->whereIn('key', persistedAdminSettingKeys())->delete();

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
