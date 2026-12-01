<?php

use App\Health\Checks\BackupFreshnessHealthCheck;
use App\Health\SystemHealthBackupFailureNotifier;
use App\Health\SystemHealthThresholds;
use App\Models\Setting;
use App\Notifications\GenericAppNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\CleanupWasSuccessful;

uses(RefreshDatabase::class)->group('system-health');

beforeEach(function () {
    config(['filesystems.disks.backups' => [
        'driver' => 'local',
        'root' => storage_path('framework/testing/backups'),
        'throw' => false,
    ]]);
    Storage::fake('backups');
});

test('backup check label follows the request locale', function () {
    $check = new BackupFreshnessHealthCheck;

    app()->setLocale('id');
    expect($check->getLabel())->toBe('Backup terakhir');

    app()->setLocale('en');
    expect($check->getLabel())->toBe('Latest backup');
});

test('backup check fails when no archive exists yet', function () {
    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('failed');
    expect($result->getNotificationMessage())->toBe(__('system_health.backup.none'));
    expect($result->meta['message_code'])->toBe('system_health.backup.none');
});

test('backup check is ok when the newest archive is fresh and non-empty', function () {
    $name = config('backup.backup.name');
    Storage::disk('backups')->put("{$name}/" . now()->format('Y-m-d-H-i-s') . '.zip', str_repeat('x', 2048));

    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('ok');
    expect($result->meta['size_bytes'])->toBe(2048);
});

test('backup check fails when the newest archive is older than 26 hours', function () {
    $name = config('backup.backup.name');
    $old = now()->subHours(27);
    Storage::disk('backups')->put("{$name}/" . $old->format('Y-m-d-H-i-s') . '.zip', str_repeat('x', 2048));

    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('failed');
    expect($result->getNotificationMessage())->toBe(__('system_health.backup.stale', ['hours' => 26]));
});

test('backup check fails when the newest archive is empty', function () {
    $name = config('backup.backup.name');
    Storage::disk('backups')->put("{$name}/" . now()->format('Y-m-d-H-i-s') . '.zip', '');

    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('failed');
    expect($result->getNotificationMessage())->toBe(__('system_health.backup.empty'));
});

test('backup check fails with a sanitized message when the disk is unreachable', function () {
    config(['filesystems.disks.backups' => [
        'driver' => 'sftp-missing-driver',
    ]]);
    Storage::forgetDisk('backups');

    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('failed');
    expect($result->meta['message_code'])->toBe('system_health.backup.unreachable');
    expect($result->getNotificationMessage())->not->toContain('password');
});

test('backup check reports an unreadable destination when reading throws unexpectedly', function () {
    config(['backup.backup.name' => new class
    {
        public function __toString(): string
        {
            throw new RuntimeException('backup name exploded');
        }
    }]);

    $result = (new BackupFreshnessHealthCheck)->run();

    expect((string) $result->status)->toBe('failed');
    expect($result->meta['message_code'])->toBe('system_health.backup.unreadable');
    expect($result->meta['message_params']['error'])->toBe('RuntimeException');
    expect($result->getNotificationMessage())->toContain('RuntimeException');
});

test('backup check messages follow the request locale for missing and fresh archives', function () {
    app()->setLocale('id');

    $missing = (new BackupFreshnessHealthCheck)->run();
    expect($missing->getNotificationMessage())->toBe('Belum ada arsip backup.');

    $name = config('backup.backup.name');
    Storage::disk('backups')->put("{$name}/" . now()->format('Y-m-d-H-i-s') . '.zip', str_repeat('x', 2048));

    $fresh = (new BackupFreshnessHealthCheck)->run();
    expect($fresh->getNotificationMessage())->toBe('Backup terakhir berhasil dibuat.');

    app()->setLocale('en');
    expect((new BackupFreshnessHealthCheck)->run()->getNotificationMessage())
        ->toBe('Latest backup was created successfully.');
});

test('scheduled backup and cleanup are registered in the scheduler', function () {
    $commands = collect(app(Schedule::class)->events())
        ->map(fn ($event) => $event->command)
        ->filter()
        ->implode("\n");

    expect($commands)
        ->toContain('backup:run')
        ->toContain('backup:clean')
        ->not->toContain('backup:stage-object-storage');
});

test('backup contains only the database and writes to the backups disk', function () {
    expect(config('backup.backup.source.files.include'))->toBe([]);
    expect(config('backup.backup.destination.disks'))->toBe(['backups']);
    // Lingkungan test memakai disk utama lokal; saat FILESYSTEM_DISK=s3 disk ini
    // mengikuti object storage utama (lihat BackupStorageConfigTest).
    expect(config('filesystems.disks.backups.driver'))->toBe('local');
});

test('backup failure is notified in-app and by email once per failure event', function () {
    Mail::fake();
    Setting::set(SystemHealthThresholds::ALERT_EMAIL, 'admin@example.com');
    $user = createTestUserWithPermissions(['system_health']);

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('dump gagal')),
    );

    // Kanal mail juga menulis baris reservasi dedupe (data.channel = mail); yang in-app adalah
    // baris tanpa channel mail, dan hanya satu per penerima.
    $inApp = DatabaseNotification::query()
        ->where('notifiable_id', $user->id)
        ->where('dedupe_key', 'like', 'system_health.backup.failed:%:' . $user->id . ':database')
        ->count();

    expect($inApp)->toBe(1);
    Mail::assertQueued(GenericAppNotification::class, fn ($mail) => $mail->eventKey === 'system_health.backup.failed');
});

test('dispatching BackupHasFailed reaches the app notifier through the spatie event handler', function () {
    // Regresi APPDOKFIN-GMEDIA-R: EventHandler spatie terdaftar lebih dulu dan melempar
    // NotificationCouldNotBeSent bila kelas notifikasi tidak ada di config, sehingga listener
    // aplikasi tidak pernah dipanggil.
    Mail::fake();
    Setting::set(SystemHealthThresholds::ALERT_EMAIL, 'admin@example.com');
    createTestUserWithPermissions(['system_health']);

    event(new BackupHasFailed(new RuntimeException('dump gagal')));

    Mail::assertQueued(GenericAppNotification::class, fn ($mail) => $mail->eventKey === 'system_health.backup.failed');
});

test('spatie backup events do not throw with the configured notification classes', function () {
    $destination = BackupDestination::create('backups', 'erp');

    event(new BackupWasSuccessful($destination));
    event(new CleanupWasSuccessful($destination));

    expect(true)->toBeTrue();
});

test('backup failure notification does not leak exception details', function () {
    Mail::fake();
    Setting::set(SystemHealthThresholds::ALERT_EMAIL, 'admin@example.com');

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('mysqldump -p rahasia tcp://10.1.2.3')),
    );

    Mail::assertQueued(GenericAppNotification::class, function ($mail) {
        return ! str_contains((string) $mail->payload['body'], 'rahasia')
            && ! str_contains((string) $mail->payload['body'], '10.1.2.3')
            && str_contains((string) $mail->payload['body'], 'RuntimeException');
    });
});
