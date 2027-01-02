<?php

use App\Actions\AnomalyGuard\ScanFinancialAnomaliesAction;
use App\Actions\Approvals\RepairMissingApprovalStepsAction;
use App\Actions\AuditLog\PruneAuditLogAction;
use App\Actions\PaymentGateway\PrunePaymentWebhookEventsAction;
use App\Actions\RecurringDocuments\ExecuteRecurringDocumentAction;
use App\Actions\RecurringJournals\ExecuteRecurringJournalAction;
use App\Actions\SecurityLogs\PruneSecurityLogsAction;
use App\Actions\Uploads\CleanupChunkedUploadsAction;
use App\Actions\VehicleLoans\CleanupVehicleLoansAction;
use App\Actions\VehicleLoans\NotifyOverdueVehicleLoansAction;
use App\Console\Commands\CheckBudgetThresholdsCommand;
use App\Console\Commands\CleanupSocialLoginTickets;
use App\Console\Commands\EscalateSupportTicketSlaCommand;
use App\Console\Commands\FillSalesBackordersCommand;
use App\Console\Commands\GenerateScheduledAssetMaintenancesCommand;
use App\Console\Commands\PruneApiKeyUsageLogsCommand;
use App\Console\Commands\PruneExpiredFieldSalesVisitsCommand;
use App\Console\Commands\PruneStaleDeviceTokens;
use App\Console\Commands\RunSubscriptionBillingCommand;
use App\Console\Commands\RunSystemHealthChecks;
use App\Console\Commands\SendPaymentRemindersCommand;
use App\Models\PosAuthSession;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentRun;
use App\Models\RecurringJournal;
use App\Services\Pivot\DeliverScheduledPivotReportService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Command\Command;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('recurring-journals:execute', function () {
    $dueJournals = RecurringJournal::due()->get();

    if ($dueJournals->isEmpty()) {
        $this->info('No recurring journals due for execution.');

        return Command::SUCCESS;
    }

    $action = app(ExecuteRecurringJournalAction::class);
    $executed = 0;
    $failed = 0;

    foreach ($dueJournals as $journal) {
        try {
            $action->execute($journal);
            $executed++;
            $this->line("  ✓ Executed: {$journal->name} (#{$journal->id})");
        } catch (Exception $e) {
            $failed++;
            $this->error("  ✗ Failed: {$journal->name} (#{$journal->id}) — {$e->getMessage()}");
            Log::error('Recurring journal execution failed', [
                'recurring_journal_id' => $journal->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    $this->info("Done. Executed: {$executed}, Failed: {$failed}");

    return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
})->purpose('Execute all due recurring journals');

Schedule::command('recurring-journals:execute')->daily();

// Dokumen berulang AR/AP (#2353): hanya jadwal aktif yang jatuh tempo <= hari ini.
Artisan::command('recurring-documents:run', function () {
    $action = app(ExecuteRecurringDocumentAction::class);
    $processed = 0;
    $executed = 0;
    $failed = 0;

    RecurringDocument::due()->chunkById(100, function ($dueDocuments) use ($action, &$processed, &$executed, &$failed): void {
        foreach ($dueDocuments as $document) {
            $processed++;

            try {
                $run = $action->execute($document);

                if (in_array($run->status, [RecurringDocumentRun::STATUS_GENERATED, RecurringDocumentRun::STATUS_POSTED], true)) {
                    $executed++;
                    $this->line("  ✓ Generated: {$document->code} — {$document->name}");
                } else {
                    $this->line("  - Skipped: {$document->code} — {$document->name} ({$run->status})");
                }
            } catch (Throwable $exception) {
                $failed++;
                $this->error("  ✗ Failed: {$document->code} — {$document->name} — {$exception->getMessage()}");
                Log::error('Recurring document execution failed', [
                    'recurring_document_id' => $document->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    });

    if ($processed === 0) {
        $this->info('No recurring documents due for execution.');

        return Command::SUCCESS;
    }

    $this->info("Done. Executed: {$executed}, Failed: {$failed}");

    return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
})->purpose('Execute all due recurring documents');

Schedule::command('recurring-documents:run')
    ->dailyAt('01:45')
    ->withoutOverlapping()
    ->name('run-recurring-documents');

// Penagihan langganan berulang (T4A-PR2b, #1090): antrean harian, tanpa tumpang tindih.
Schedule::command(RunSubscriptionBillingCommand::class)
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->name('run-subscription-billing');

// Pengingat tagihan (#2248): 01:00 UTC = 08:00 WIB. Tidak mengirim apa pun selama nonaktif di Pengaturan.
Schedule::command(SendPaymentRemindersCommand::class)
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->name('send-payment-reminders');

// Kekurangan pesanan (#2261) biasanya terisi lewat antrean begitu stok masuk; ini hanya mengisi yang terlewat.
Schedule::command(FillSalesBackordersCommand::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('fill-sales-backorders');

Schedule::command(CleanupSocialLoginTickets::class)
    ->everyFiveMinutes()
    ->name('cleanup-social-login-tickets');

Artisan::command('security-logs:prune', function () {
    $deleted = app(PruneSecurityLogsAction::class)->execute();

    $this->info("Security logs pruned: {$deleted}");

    return Command::SUCCESS;
})->purpose('Delete security logs older than the retention setting');

Schedule::command('security-logs:prune')
    ->daily()
    ->name('prune-security-logs');

Artisan::command('audit-logs:prune', function () {
    $deleted = app(PruneAuditLogAction::class)->execute();

    $this->info("Audit logs pruned: {$deleted}");

    return Command::SUCCESS;
})->purpose('Delete audit (activity) logs older than the retention setting');

Schedule::command('audit-logs:prune')
    ->daily()
    ->name('prune-audit-logs');

Artisan::command('payment-webhook-events:prune', function () {
    $deleted = app(PrunePaymentWebhookEventsAction::class)->execute();

    $this->info("Payment webhook events pruned: {$deleted}");

    return Command::SUCCESS;
})->purpose('Delete operational payment webhook events (duplicate / rejected signature) older than 365 days');

Schedule::command('payment-webhook-events:prune')
    ->daily()
    ->name('prune-payment-webhook-events');

// Sesi handshake PKCE POS yang kedaluwarsa > 24 jam (T6C-POS-PR1, #1244).
Schedule::command('model:prune', ['--model' => [PosAuthSession::class]])
    ->daily()
    ->name('prune-pos-auth-sessions');

Schedule::command(PruneStaleDeviceTokens::class)
    ->daily()
    ->name('prune-stale-device-tokens');

Schedule::command(PruneApiKeyUsageLogsCommand::class)
    ->daily()
    ->name('prune-api-key-usage-logs');

Schedule::command(PruneExpiredFieldSalesVisitsCommand::class)
    ->daily()
    ->name('prune-expired-field-sales-visits');

Schedule::command('assistant:prune')
    ->daily()
    ->name('prune-assistant-history');

Schedule::command('assistant:reap-stuck')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('reap-stuck-assistant-turns');

Schedule::command('journals:detect-cross-branch', ['--posted-only'])
    ->weekly()
    ->mondays()
    ->at('06:00');

Artisan::command('anomaly-guard:scan {--days=30}', function () {
    $days = max(1, min(90, (int) $this->option('days')));
    $result = app(ScanFinancialAnomaliesAction::class)->executeForActiveCompanies($days);

    $this->info(sprintf(
        'Anomaly guard scan complete. Companies: %d. Rules: %d. Created: %d. Open: %d.',
        $result['companies'],
        $result['scanned_rules'],
        $result['created_count'],
        $result['open_count'],
    ));

    return Command::SUCCESS;
})->purpose('Scan statutory journals, bills, and payments for financial anomalies');

Schedule::command('anomaly-guard:scan')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->name('proactive-financial-anomaly-scan');

Artisan::command('vehicle-loans:cleanup {--dry-run : Audit only without deleting data}', function () {
    $stats = app(CleanupVehicleLoansAction::class)->execute((bool) $this->option('dry-run'));

    $this->info(sprintf(
        'Photos deleted: %d. Drafts expired: %d%s',
        $stats['photos_deleted'],
        $stats['drafts_expired'],
        $this->option('dry-run') ? ' (dry run)' : '',
    ));

    return Command::SUCCESS;
})->purpose('Delete expired vehicle-loan photos and cancel stale drafts');

Artisan::command('vehicle-loans:notify-overdue {--dry-run : Audit only without writing data}', function () {
    $stats = app(NotifyOverdueVehicleLoansAction::class)->execute((bool) $this->option('dry-run'));

    $this->info(sprintf(
        'Overdue loans notified: %d%s',
        $stats['notified'],
        $this->option('dry-run') ? ' (dry run)' : '',
    ));

    return Command::SUCCESS;
})->purpose('Notify requesters about overdue vehicle loans');

Artisan::command('uploads:cleanup {--dry-run : Audit only without deleting data}', function () {
    $stats = app(CleanupChunkedUploadsAction::class)->execute((bool) $this->option('dry-run'));

    $this->info(sprintf(
        'Expired uploads removed: %d (chunk dirs: %d, temp files: %d)%s',
        $stats['uploads_deleted'],
        $stats['chunk_dirs_deleted'],
        $stats['temp_files_deleted'],
        $this->option('dry-run') ? ' (dry run)' : '',
    ));

    return Command::SUCCESS;
})->purpose('Delete chunk uploads and temp files older than 24 hours');

Schedule::command('uploads:cleanup')
    ->hourly()
    ->name('cleanup-chunked-uploads');

Schedule::command('vehicle-loans:cleanup')->dailyAt('02:00');
Schedule::command('vehicle-loans:notify-overdue')->everyThirtyMinutes();

// Peringatan ambang anggaran 80/90/100% (#2357): evaluasi harian, idempoten lewat idempotency_key.
Schedule::command(CheckBudgetThresholdsCommand::class)
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->name('check-budget-thresholds');

Schedule::command(GenerateScheduledAssetMaintenancesCommand::class)
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->name('generate-scheduled-asset-maintenances');

// Eskalasi SLA tiket dukungan (#2361): ambang 80% dan pelanggaran, idempoten lewat idempotency_key.
Schedule::command(EscalateSupportTicketSlaCommand::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('support-tickets-escalate-sla');

Artisan::command('approvals:repair-missing-steps {--dry-run : Audit only without writing data}', function () {
    $report = app(RepairMissingApprovalStepsAction::class)->execute(
        (bool) $this->option('dry-run'),
    );

    if ($report['total'] === 0) {
        $this->info('No approval requests missing steps were found.');

        return Command::SUCCESS;
    }

    $this->info(
        sprintf(
            'Found %d approval request(s) missing steps.',
            $report['total'],
        ),
    );

    $this->table(
        [
            'Request ID',
            'Flow ID',
            'Flow Code',
            'Status',
            'Current Step',
            'Flow Steps',
            'Outcome',
        ],
        array_map(
            static fn (array $item) => [
                $item['approval_request_id'],
                $item['approval_flow_id'],
                $item['approval_flow_code'],
                $item['status'],
                $item['current_step_order'],
                $item['flow_step_count'],
                $item['outcome'],
            ],
            $report['items'],
        ),
    );

    $this->line('');
    $this->info(sprintf('Repaired: %d', $report['repaired']));
    $this->warn(sprintf('Skipped: %d', $report['skipped']));
    $this->line(
        $report['dry_run']
            ? 'Dry run only. Re-run without --dry-run to apply the repair.'
            : 'Repair completed.',
    );

    return Command::SUCCESS;
})->purpose('Audit or repair approval requests that are missing request steps');

Schedule::call(fn () => Artisan::call('approvals:repair-missing-steps'))
    ->daily()
    ->name('repair-missing-approval-steps');

// Kesehatan sistem: pemeriksaan tiap 5 menit. Heartbeat scheduler & antrian dipakai cek
// "scheduler terakhir jalan" dan "worker hidup".
Schedule::command(RunSystemHealthChecks::class)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('system-health-run');

Schedule::command('health:schedule-check-heartbeat')
    ->everyMinute()
    ->name('system-health-schedule-heartbeat');

Schedule::command('health:queue-check-heartbeat')
    ->everyFiveMinutes()
    ->name('system-health-queue-heartbeat');

// Backup harian: hanya dump database ke disk 'backups'. Berkas object storage sengaja tidak
// diikutkan (#694). Cleanup retensi di 02:30 (config/backup.php).
// Notifikasi gagal lewat SystemHealthServiceProvider.
Schedule::command('backup:run')
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->name('backup-run-database');

Schedule::command('backup:clean')
    ->dailyAt('02:30')
    ->name('backup-clean');

// Scheduled Pivot BI (T8B-BI1, #1648): kirim laporan pivot terjadwal tiap 15 menit.
Artisan::command('pivot-bi:dispatch-scheduled', function () {
    $summary = app(DeliverScheduledPivotReportService::class)->dispatchDue();

    $this->info(sprintf(
        'Scheduled pivot reports: %d schedule(s), %d delivered, %d skipped, %d failed.',
        $summary['schedules'],
        $summary['delivered'],
        $summary['skipped'],
        $summary['failed'],
    ));

    return Command::SUCCESS;
})->purpose('Deliver due scheduled pivot reports');

Schedule::command('pivot-bi:dispatch-scheduled')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('pivot-bi-dispatch-scheduled');
