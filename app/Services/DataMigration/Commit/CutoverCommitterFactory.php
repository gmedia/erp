<?php

namespace App\Services\DataMigration\Commit;

use App\Exceptions\ApiErrorException;
use App\Services\DataMigration\MigrationPresetRegistry;

/**
 * Memilih committer per entity type cutover (T7A-PR4, #1600). Diselesaikan lewat container sehingga
 * dependensi (poster jurnal, perekam jejak, StockPostingService) selalu segar per job.
 */
final class CutoverCommitterFactory
{
    public function make(string $entityType): AbstractCutoverCommitter
    {
        return match ($entityType) {
            MigrationPresetRegistry::ENTITY_CUSTOMERS,
            MigrationPresetRegistry::ENTITY_SUPPLIERS,
            MigrationPresetRegistry::ENTITY_PRODUCTS => app(MasterRecordCommitter::class),
            MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => app(GlOpeningBalanceCommitter::class),
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => app(OpenArInvoiceCommitter::class),
            MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => app(OpenApBillCommitter::class),
            MigrationPresetRegistry::ENTITY_OPENING_INVENTORY => app(OpeningInventoryCommitter::class),
            MigrationPresetRegistry::ENTITY_FIXED_ASSETS => app(FixedAssetCommitter::class),
            default => throw ApiErrorException::translated(
                422,
                'data_migration.commit_unsupported_entity',
                'data_migration.dry_run.unsupported_entity_type',
                ['type' => $entityType],
            ),
        };
    }
}
