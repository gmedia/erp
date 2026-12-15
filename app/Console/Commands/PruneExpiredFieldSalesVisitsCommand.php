<?php

namespace App\Console\Commands;

use App\Actions\FieldSales\PruneExpiredFieldSalesVisitsAction;
use Illuminate\Console\Command;

class PruneExpiredFieldSalesVisitsCommand extends Command
{
    protected $signature = 'field-sales:prune-expired {--dry-run : Audit only without deleting data}';

    protected $description = 'Delete Field Sales visits and photos past their retention date';

    public function handle(PruneExpiredFieldSalesVisitsAction $action): int
    {
        $stats = $action->execute((bool) $this->option('dry-run'));

        $this->info(sprintf(
            'Expired visits pruned: %d (photos: %d, files: %d)%s',
            $stats['visits_deleted'],
            $stats['photos_deleted'],
            $stats['files_deleted'],
            $this->option('dry-run') ? ' (dry run)' : '',
        ));

        return self::SUCCESS;
    }
}
