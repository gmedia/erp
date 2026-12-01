<?php

use App\Backup\BackupRetentionSettings;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class)->group('admin-settings');

function backupRetentionEditor(): void
{
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);
}

test('migrasi membuat key retensi backup dengan default yang sama seperti config', function () {
    foreach (BackupRetentionSettings::definitions() as $key => $definition) {
        $setting = Setting::query()->where('key', $key)->first();

        expect($setting)->not->toBeNull()
            ->and($setting->group)->toBe(BackupRetentionSettings::GROUP)
            ->and($setting->type)->toBe('integer')
            ->and(Setting::get($key))->toBe($definition['default']);
    }
});

test('migrasi retensi backup idempoten dan tidak menimpa nilai admin', function () {
    Setting::query()
        ->where('key', BackupRetentionSettings::KEEP_ALL_DAYS)
        ->update(['value' => '42']);

    $migration = require database_path('migrations/2026_12_01_000002_add_backup_retention_settings.php');
    $migration->up();
    $migration->up();

    expect(Setting::query()->where('key', BackupRetentionSettings::KEEP_ALL_DAYS)->count())->toBe(1)
        ->and(Setting::get(BackupRetentionSettings::KEEP_ALL_DAYS))->toBe(42);
});

test('nilai retensi backup yang valid dapat disimpan', function () {
    backupRetentionEditor();

    $this->putJson('/api/admin-settings', [
        'backup_keep_all_days' => 14,
        'backup_keep_daily_days' => 30,
        'backup_keep_weekly_weeks' => 12,
        'backup_keep_monthly_months' => 6,
        'backup_keep_yearly_years' => 3,
        'backup_max_storage_mb' => 8000,
    ])->assertOk();

    expect(Setting::get(BackupRetentionSettings::KEEP_ALL_DAYS))->toBe(14)
        ->and(Setting::get(BackupRetentionSettings::KEEP_DAILY_DAYS))->toBe(30)
        ->and(Setting::get(BackupRetentionSettings::KEEP_WEEKLY_WEEKS))->toBe(12)
        ->and(Setting::get(BackupRetentionSettings::KEEP_MONTHLY_MONTHS))->toBe(6)
        ->and(Setting::get(BackupRetentionSettings::KEEP_YEARLY_YEARS))->toBe(3)
        ->and(Setting::get(BackupRetentionSettings::MAX_STORAGE_MB))->toBe(8000);
});

test('nilai retensi backup di luar rentang ditolak', function () {
    backupRetentionEditor();

    $invalidValues = [
        'backup_keep_all_days' => [0, 91],
        'backup_keep_daily_days' => [0, 366],
        'backup_keep_weekly_weeks' => [-1, 105],
        'backup_keep_monthly_months' => [-1, 61],
        'backup_keep_yearly_years' => [-1, 11],
        'backup_max_storage_mb' => [99, 100001],
    ];

    foreach ($invalidValues as $key => $values) {
        foreach ($values as $value) {
            $this->putJson('/api/admin-settings', [$key => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors([$key]);
        }
    }
});

test('retensi harian lebih kecil dari simpan semua ditolak', function () {
    backupRetentionEditor();

    $this->putJson('/api/admin-settings', [
        'backup_keep_all_days' => 30,
        'backup_keep_daily_days' => 10,
    ])->assertStatus(422)->assertJsonValidationErrors(['backup_keep_daily_days']);

    // Nilai sama masih boleh: periode harian tepat mencakup periode simpan semua.
    $this->putJson('/api/admin-settings', [
        'backup_keep_all_days' => 30,
        'backup_keep_daily_days' => 30,
    ])->assertOk();
});

test('pesan kesalahan urutan retensi mengikuti locale', function (string $locale, string $expected) {
    backupRetentionEditor();

    $this->withHeader('X-Locale', $locale)
        ->putJson('/api/admin-settings', [
            'backup_keep_all_days' => 30,
            'backup_keep_daily_days' => 10,
        ])->assertStatus(422)
        ->assertJsonPath('errors.backup_keep_daily_days.0', $expected);
})->with([
    ['en', 'Daily retention must be at least the keep-all retention.'],
    ['id', 'Retensi harian harus minimal sama dengan retensi simpan semua.'],
]);

test('setting retensi yang belum ada jatuh ke default terdokumentasi', function () {
    Setting::query()->where('group', BackupRetentionSettings::GROUP)->delete();

    foreach (BackupRetentionSettings::definitions() as $key => $definition) {
        expect(BackupRetentionSettings::get($key))->toBe($definition['default']);
    }

    expect(BackupRetentionSettings::configOverrides())
        ->toBe([
            'backup.cleanup.default_strategy.keep_all_backups_for_days' => 7,
            'backup.cleanup.default_strategy.keep_daily_backups_for_days' => 16,
            'backup.cleanup.default_strategy.keep_weekly_backups_for_weeks' => 8,
            'backup.cleanup.default_strategy.keep_monthly_backups_for_months' => 4,
            'backup.cleanup.default_strategy.keep_yearly_backups_for_years' => 2,
            'backup.cleanup.default_strategy.delete_oldest_backups_when_using_more_megabytes_than' => 5000,
        ]);
});

test('nilai tersimpan di luar rentang jatuh ke default saat dibaca', function () {
    Setting::set(BackupRetentionSettings::KEEP_ALL_DAYS, 0);
    Setting::set(BackupRetentionSettings::MAX_STORAGE_MB, 1);

    expect(BackupRetentionSettings::get(BackupRetentionSettings::KEEP_ALL_DAYS))->toBe(7)
        ->and(BackupRetentionSettings::get(BackupRetentionSettings::MAX_STORAGE_MB))->toBe(5000)
        ->and(BackupRetentionSettings::get(BackupRetentionSettings::KEEP_WEEKLY_WEEKS))->toBe(8);
});

test('perubahan retensi backup tercatat di audit log', function () {
    backupRetentionEditor();

    $this->putJson('/api/admin-settings', [
        'backup_keep_all_days' => 10,
    ])->assertOk();

    $setting = Setting::query()->where('key', BackupRetentionSettings::KEEP_ALL_DAYS)->firstOrFail();

    $activity = Activity::query()
        ->where('subject_type', Setting::class)
        ->where('subject_id', $setting->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->log_name)->toBe('finance')
        ->and($activity->attribute_changes['old']['value'])->toBe('7')
        ->and($activity->attribute_changes['attributes']['value'])->toBe('10');
});
