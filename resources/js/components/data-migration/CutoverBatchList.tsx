'use client';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useMigrationBatches } from '@/hooks/useDataMigration';
import { useDebounce } from '@/hooks/useDebounce';
import type {
    MigrationBatch,
    MigrationBatchStatus,
} from '@/types/data-migration';
import { formatDateTime, formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import {
    BatchStatusBadge,
    useDataMigrationLabels,
} from './DataMigrationBadges';
import { batchDisplayName } from './data-migration-helpers';

const STATUS_FILTERS: MigrationBatchStatus[] = [
    'draft',
    'staged',
    'validated',
    'dry_run_failed',
    'committing',
    'committed',
    'rolled_back',
    'failed',
];

const ALL = 'all';

export function CutoverBatchList({
    onOpen,
}: Readonly<{ onOpen: (batch: MigrationBatch) => void }>) {
    const { t } = useTranslation();
    const { entityLabel, sourceLabel } = useDataMigrationLabels();
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState<string>(ALL);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const debouncedSearch = useDebounce(search, 300);

    const query = useMigrationBatches({
        page,
        per_page: perPage,
        status: status === ALL ? undefined : status,
        q: debouncedSearch || undefined,
    });

    const batches = query.data?.data ?? [];
    const meta = query.data?.meta;

    const rowsSummary = (batch: MigrationBatch) =>
        t('data_migration.ui.list.rows_summary', {
            valid: formatNumber(batch.valid_rows),
            invalid: formatNumber(batch.invalid_rows),
        });

    const emptyState = (
        <p className="py-8 text-center text-sm text-muted-foreground">
            {query.isLoading
                ? t('data_migration.ui.list.loading')
                : t('data_migration.ui.list.empty')}
        </p>
    );

    return (
        <section className="space-y-3" data-testid="cutover-batch-list">
            <div className="flex flex-wrap items-center gap-2">
                <Input
                    value={search}
                    onChange={(event) => {
                        setSearch(event.target.value);
                        setPage(1);
                    }}
                    placeholder={t('data_migration.ui.list.search_placeholder')}
                    aria-label={t('data_migration.ui.list.search_placeholder')}
                    className="max-w-sm rounded-lg"
                />
                <Select
                    value={status}
                    onValueChange={(value) => {
                        setStatus(value);
                        setPage(1);
                    }}
                >
                    <SelectTrigger
                        className="w-48"
                        aria-label={t('data_migration.ui.list.filter_status')}
                        data-testid="batch-status-filter"
                    >
                        <span className="flex-1 truncate text-left">
                            {status === ALL
                                ? t('data_migration.ui.list.all_statuses')
                                : t(`data_migration.ui.status.${status}`)}
                        </span>
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={ALL}>
                            {t('data_migration.ui.list.all_statuses')}
                        </SelectItem>
                        {STATUS_FILTERS.map((value) => (
                            <SelectItem key={value} value={value}>
                                {t(`data_migration.ui.status.${value}`)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>

            <div className="hidden rounded-xl bg-card md:block">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>
                                {t('data_migration.ui.list.column_batch')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.list.column_entity')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.list.column_status')}
                            </TableHead>
                            <TableHead className="text-right">
                                {t('data_migration.ui.list.column_rows')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.list.column_created')}
                            </TableHead>
                            <TableHead className="text-right">
                                {t('data_migration.ui.list.column_actions')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {batches.length === 0 ? (
                            <TableRow>
                                <TableCell colSpan={6}>{emptyState}</TableCell>
                            </TableRow>
                        ) : (
                            batches.map((batch) => (
                                <TableRow
                                    key={batch.ulid}
                                    data-testid={`batch-row-${batch.ulid}`}
                                >
                                    <TableCell>
                                        <div className="space-y-0.5">
                                            <p className="font-medium">
                                                {batchDisplayName(batch)}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {sourceLabel(
                                                    batch.source_system,
                                                )}
                                            </p>
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {entityLabel(batch.entity_type)}
                                    </TableCell>
                                    <TableCell>
                                        <BatchStatusBadge
                                            status={batch.status}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right text-muted-foreground tabular-nums">
                                        {rowsSummary(batch)}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground tabular-nums">
                                        {formatDateTime(batch.created_at)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => onOpen(batch)}
                                            data-testid={`open-batch-${batch.ulid}`}
                                        >
                                            {t('data_migration.ui.list.open')}
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </div>

            <div className="grid gap-2 md:hidden" data-testid="batch-cards">
                {batches.length === 0 ? (
                    <div className="rounded-xl bg-card px-4">{emptyState}</div>
                ) : (
                    batches.map((batch) => (
                        <article
                            key={batch.ulid}
                            className="min-w-0 space-y-2 rounded-xl bg-card p-4"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-medium">
                                        {batchDisplayName(batch)}
                                    </p>
                                    <p className="truncate text-xs text-muted-foreground">
                                        {sourceLabel(batch.source_system)} -{' '}
                                        {entityLabel(batch.entity_type)}
                                    </p>
                                </div>
                                <BatchStatusBadge status={batch.status} />
                            </div>
                            <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                                <span className="tabular-nums">
                                    {rowsSummary(batch)}
                                </span>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => onOpen(batch)}
                                >
                                    {t('data_migration.ui.list.open')}
                                </Button>
                            </div>
                        </article>
                    ))
                )}
            </div>

            {meta && (
                <DataTablePagination
                    pagination={{
                        page: meta.current_page,
                        per_page: meta.per_page,
                        total: meta.total,
                        last_page: meta.last_page,
                        from: meta.from ?? 0,
                        to: meta.to ?? 0,
                    }}
                    onPageChange={setPage}
                    onPageSizeChange={(size) => {
                        setPerPage(size);
                        setPage(1);
                    }}
                    disabled={query.isLoading}
                />
            )}
        </section>
    );
}
