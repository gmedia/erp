<?php

namespace App\Console\Commands;

use App\Models\ApiKeyUsageLog;
use Illuminate\Console\Command;

/**
 * Pangkas log pemakaian API key yang lebih tua dari retensi (T4E-PR1, #1088).
 * Dihapus per batch agar tidak mengunci tabel besar dalam satu statement.
 */
class PruneApiKeyUsageLogsCommand extends Command
{
    private const BATCH_SIZE = 1000;

    protected $signature = 'api-keys:prune-usage-logs {--days= : Override retensi (hari)}';

    protected $description = 'Delete API key usage logs older than the retention window';

    public function handle(): int
    {
        $option = $this->option('days');
        $days = max(1, is_numeric($option) ? (int) $option : (int) config('api_keys.usage_log_retention_days', 90));
        $cutoff = now()->subDays($days);

        $deleted = 0;

        do {
            $ids = ApiKeyUsageLog::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted += ApiKeyUsageLog::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH_SIZE);

        $this->info("Pruned {$deleted} API key usage logs older than {$days} days.");

        return self::SUCCESS;
    }
}
