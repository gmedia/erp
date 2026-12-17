import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type {
    MigrationBatchStatus,
    MigrationEntityType,
    MigrationRowStatus,
    MigrationSourceSystem,
} from '@/types/data-migration';
import { batchStatusVariant, rowStatusVariant } from './data-migration-helpers';

export function BatchStatusBadge({
    status,
}: Readonly<{ status: MigrationBatchStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge
            variant={batchStatusVariant(status)}
            data-testid="batch-status"
            data-status={status}
        >
            {t(`data_migration.ui.status.${status}`)}
        </Badge>
    );
}

export function RowStatusBadge({
    status,
}: Readonly<{ status: MigrationRowStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={rowStatusVariant(status)} data-status={status}>
            {t(`data_migration.ui.row_status.${status}`)}
        </Badge>
    );
}

export function useDataMigrationLabels() {
    const { t } = useTranslation();

    return {
        entityLabel: (entityType: MigrationEntityType | null | undefined) =>
            entityType ? t(`data_migration.ui.entity.${entityType}`) : '-',
        sourceLabel: (source: MigrationSourceSystem | null | undefined) =>
            source ? t(`data_migration.ui.source.${source}`) : '-',
    };
}
