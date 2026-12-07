<?php

namespace App\Console\Commands;

use App\Actions\Subscriptions\RunSubscriptionBillingAction;
use App\Jobs\Subscriptions\RunSubscriptionBillingBatchJob;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class RunSubscriptionBillingCommand extends Command
{
    protected $signature = 'subscriptions:run-billing
        {--date= : Tanggal acuan YYYY-MM-DD (default hari ini)}
        {--dry-run : Hanya tampilkan pratinjau tanpa menerbitkan faktur}
        {--sync : Jalankan langsung (tanpa antrean)}';

    protected $description = 'Terbitkan faktur langganan jatuh tempo dan tandai tagihan terlambat';

    public function handle(RunSubscriptionBillingAction $action): int
    {
        try {
            $asOf = Carbon::parse((string) ($this->option('date') ?: now()->toDateString()))->toDateString();
        } catch (Throwable) {
            $this->error('Format --date tidak valid (YYYY-MM-DD).');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $preview = $action->preview($asOf);
            $this->info(sprintf('Dry run %s: %d langganan jatuh tempo, estimasi total %s.', $asOf, $preview['count'], $preview['estimated_total']));

            return self::SUCCESS;
        }

        if (! $this->option('sync')) {
            RunSubscriptionBillingBatchJob::dispatch($asOf);
            $this->info("Batch penagihan langganan {$asOf} dijadwalkan ke antrean.");

            return self::SUCCESS;
        }

        $summary = $action->execute($asOf);
        $this->info(sprintf(
            'Selesai %s: diproses %d, faktur baru %d, sudah ada %d, gagal %d, tagihan terlambat %d.',
            $asOf,
            $summary['processed'],
            $summary['created'],
            $summary['existing'],
            $summary['failed'],
            $summary['overdue_records'],
        ));

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
