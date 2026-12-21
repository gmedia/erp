<?php

namespace App\Health;

use App\Jobs\DispatchSystemHealthWebhookJob;
use App\Models\Permission;
use App\Models\User;
use App\Notifiables\SystemHealthBackupFailedEvent;
use App\Notifications\GenericAppNotification;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Backup\Events\BackupHasFailed;
use Throwable;

/**
 * Mengirim notifikasi ketika backup terjadwal gagal: in-app ke pengguna ber-permission
 * system_health, email ke alamat admin IT dari Pengaturan, dan webhook HTTPS eksternal
 * bila dikonfigurasi. Pesan tidak menyertakan path, host, atau kredensial: hanya nama
 * kelas exception.
 */
class SystemHealthBackupFailureNotifier
{
    private const EVENT_BACKUP_FAILED = 'system_health.backup.failed';

    public function __construct(private readonly NotificationService $notifications)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    public function notify(BackupHasFailed $event): void
    {
        $exceptionName = class_basename($event->exception);
        $payload = [
            'title' => 'Backup gagal',
            'body' => 'Backup database terjadwal gagal (' . $exceptionName . '). Periksa Kesehatan Sistem.',
            'check' => 'backup',
            'to' => 'failed',
        ];

        try {
            $this->notifications->send(new SystemHealthBackupFailedEvent(
                failureId: (string) Str::uuid(),
                audience: $this->audience(),
                payload: $payload,
            ));

            $email = SystemHealthThresholds::alertEmail();

            if ($email !== null) {
                Mail::send(new GenericAppNotification(
                    eventKey: 'system_health.backup.failed',
                    payload: $payload,
                    targetUrl: '/system-health',
                    recipientEmail: $email,
                ));
            }
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Backup failure notification could not be sent.');
        }

        try {
            $this->dispatchWebhookAlert($payload['title'], $payload['body']);
        } catch (Throwable $exception) {
            Log::warning('System health webhook dispatch failed.', [
                'check' => 'backup',
                'current_status' => 'failed',
                'exception' => $exception::class,
            ]);
        }
    }

    private function dispatchWebhookAlert(string $title, string $message): void
    {
        $url = trim((string) config('system_health.alert_webhook_url', ''));
        $secret = trim((string) config('system_health.alert_webhook_secret', ''));

        if ($url === '' || $secret === '') {
            return;
        }

        $now = now();

        DispatchSystemHealthWebhookJob::dispatch(
            event: self::EVENT_BACKUP_FAILED,
            deliveryId: (string) Str::uuid(),
            timestamp: $now->getTimestamp(),
            check: 'backup',
            previousStatus: null,
            currentStatus: 'failed',
            title: SystemHealthSanitizer::alertText($title, 500),
            message: SystemHealthSanitizer::alertText($message, 500),
            occurredAt: $now->toIso8601String(),
        );
    }

    /**
     * @return Collection<int, User>
     */
    private function audience(): Collection
    {
        $permission = Permission::query()->where('name', 'system_health')->first();

        if ($permission === null) {
            return collect();
        }

        return User::query()
            ->whereHas('employee.permissions', fn ($query) => $query->whereKey($permission->id))
            ->get();
    }
}
