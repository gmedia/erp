<?php

use App\Backup\BackupRetentionSettings;
use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('system-health');

beforeEach(function () {
    config(['filesystems.disks.backups' => [
        'driver' => 'local',
        'root' => storage_path('framework/testing/backups'),
        'throw' => false,
    ]]);
    Storage::fake('backups');
});

/**
 * @return array{disk: Filesystem, newest: string, old: string}
 */
function seedBackupArchives(): array
{
    $disk = Storage::disk('backups');
    $name = config('backup.backup.name');

    $newest = "{$name}/" . now()->format('Y-m-d-H-i-s') . '.zip';
    $old = "{$name}/" . now()->subDays(10)->format('Y-m-d-H-i-s') . '.zip';

    $disk->put($newest, str_repeat('x', 256));
    $disk->put($old, str_repeat('x', 256));

    return ['disk' => $disk, 'newest' => $newest, 'old' => $old];
}

test('backup:clean memakai retensi yang tersimpan di setting', function () {
    $archives = seedBackupArchives();

    Setting::set(BackupRetentionSettings::KEEP_ALL_DAYS, 1);
    Setting::set(BackupRetentionSettings::KEEP_DAILY_DAYS, 1);
    Setting::set(BackupRetentionSettings::KEEP_WEEKLY_WEEKS, 0);
    Setting::set(BackupRetentionSettings::KEEP_MONTHLY_MONTHS, 0);
    Setting::set(BackupRetentionSettings::KEEP_YEARLY_YEARS, 0);
    Setting::set(BackupRetentionSettings::MAX_STORAGE_MB, 100000);

    $this->artisan('backup:clean')->assertSuccessful();

    // Arsip 10 hari lalu berada di luar semua periode retensi yang diatur.
    expect($archives['disk']->exists($archives['old']))->toBeFalse()
        // Arsip terbaru tidak pernah dihapus.
        ->and($archives['disk']->exists($archives['newest']))->toBeTrue()
        // Nilai tersimpan benar-benar diterapkan ke config yang dibaca command.
        ->and(config('backup.cleanup.default_strategy.keep_all_backups_for_days'))->toBe(1)
        ->and(config('backup.cleanup.default_strategy.keep_daily_backups_for_days'))->toBe(1);
});

test('backup:clean memakai default config ketika setting retensi belum ada', function () {
    $archives = seedBackupArchives();

    Setting::query()->where('group', BackupRetentionSettings::GROUP)->delete();

    $this->artisan('backup:clean')->assertSuccessful();

    // Default 7 hari simpan semua + 16 hari harian + 8 minggu: arsip 10 hari masih disimpan.
    expect($archives['disk']->exists($archives['old']))->toBeTrue()
        ->and($archives['disk']->exists($archives['newest']))->toBeTrue();
});
