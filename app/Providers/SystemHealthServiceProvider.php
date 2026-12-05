<?php

namespace App\Providers;

use App\Console\Commands\CleanupBackupsCommand;
use App\Health\Checks\AppVersionCheck;
use App\Health\Checks\AssistantProviderCheck;
use App\Health\Checks\BackupFreshnessHealthCheck;
use App\Health\Checks\ContainerResourcesCheck;
use App\Health\Checks\DatabaseHealthCheck;
use App\Health\Checks\DiskUsageHealthCheck;
use App\Health\Checks\ObjectStorageCheck;
use App\Health\Checks\PendingMigrationsCheck;
use App\Health\Checks\ProductionConfigCheck;
use App\Health\Checks\RedisHealthCheck;
use App\Health\Checks\SchedulerHeartbeatHealthCheck;
use App\Health\SystemHealthBackupFailureNotifier;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Backup\Commands\CleanupCommand;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Facades\Health;

class SystemHealthServiceProvider extends ServiceProvider
{
    /**
     * Ganti command `backup:clean` paket dengan versi yang menerapkan retensi
     * dari Pengaturan Admin sebelum cleanup berjalan.
     */
    public function register(): void
    {
        $this->app->bind(CleanupCommand::class, CleanupBackupsCommand::class);
    }

    public function boot(): void
    {
        Event::listen(
            BackupHasFailed::class,
            fn (BackupHasFailed $event) => app(SystemHealthBackupFailureNotifier::class)->notify($event),
        );

        Health::checks([
            BackupFreshnessHealthCheck::new()->name('backup'),
            DatabaseHealthCheck::new()->name('database')->label('Database'),
            RedisHealthCheck::new()->name('redis')->label('Valkey / Redis'),
            ObjectStorageCheck::new()->name('object_storage')->label('Object storage'),
            AssistantProviderCheck::new()->name('assistant_provider')->label('Asisten AI'),
            PendingMigrationsCheck::new()->name('migrations')->label('Migrations'),
            QueueCheck::new()->name('queue')->label('Queue')->onQueue('default'),
            SchedulerHeartbeatHealthCheck::new()->name('scheduler')->label('Scheduler'),
            DiskUsageHealthCheck::new()->name('disk')->label('App disk'),
            ProductionConfigCheck::new()->name('production_config')->label('Production config'),
            AppVersionCheck::new()->name('version')->label('Version'),
            ContainerResourcesCheck::new()->name('container_resources')->label('Container CPU & memory'),
        ]);
    }
}
