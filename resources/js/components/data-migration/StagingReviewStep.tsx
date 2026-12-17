'use client';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { KpiCard } from '@/components/common/KpiCard';
import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useMigrationPresets,
    useMigrationRows,
} from '@/hooks/useDataMigration';
import type {
    MigrationBatch,
    MigrationRowStatus,
    MigrationStagingRow,
} from '@/types/data-migration';
import { formatNumber } from '@/utils/formatters';
import { CheckCircle2, ListChecks, XCircle } from 'lucide-react';
import { useState } from 'react';
import { RowStatusBadge } from './DataMigrationBadges';
import { normalizeRowErrors, rowPreview } from './data-migration-helpers';

type RowFilter = 'all' | 'valid' | 'invalid';

function RowErrors({
    row,
    testId,
}: Readonly<{ row: MigrationStagingRow; testId?: string }>) {
    const { t } = useTranslation();
    const errors = normalizeRowErrors(row.errors);

    if (errors.length === 0) {
        return (
            <span className="text-xs text-muted-foreground">
                {t('data_migration.ui.staging.no_errors')}
            </span>
        );
    }

    return (
        <ul className="space-y-0.5" data-testid={testId}>
            {errors.map(({ field, messages }) => (
                <li key={field} className="text-xs text-destructive-foreground">
                    <span className="font-medium">{field}:</span>{' '}
                    {messages.join(' ')}
                </li>
            ))}
        </ul>
    );
}

function RowPreview({
    row,
    fields,
}: Readonly<{ row: MigrationStagingRow; fields: string[] }>) {
    const preview = rowPreview(row, fields);

    if (preview.length === 0) {
        return <span className="text-xs text-muted-foreground">-</span>;
    }

    return (
        <p className="text-xs text-muted-foreground">
            {preview.map(({ field, value }, index) => (
                <span key={field}>
                    {index > 0 && ' | '}
                    <span className="text-foreground">{value}</span>
                </span>
            ))}
        </p>
    );
}

export function StagingReviewStep({
    batch,
    canEdit,
    onBackToMapping,
    onContinue,
}: Readonly<{
    batch: MigrationBatch;
    canEdit: boolean;
    onBackToMapping: () => void;
    onContinue: () => void;
}>) {
    const { t } = useTranslation();
    const presets = useMigrationPresets();
    const [filter, setFilter] = useState<RowFilter>('all');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);

    const rows = useMigrationRows(batch.ulid, {
        page,
        per_page: perPage,
        status: filter === 'all' ? undefined : (filter as MigrationRowStatus),
    });
    const fieldNames =
        presets.data?.entity_types
            .find((item) => item.key === batch.entity_type)
            ?.fields.map((field) => field.field) ?? [];
    const data = rows.data?.data ?? [];
    const meta = rows.data?.meta;
    const hasInvalid = batch.invalid_rows > 0;

    return (
        <div className="space-y-4" data-testid="staging-review-step">
            <div className="grid gap-3 sm:grid-cols-3">
                <KpiCard
                    title={t('data_migration.ui.staging.total_rows')}
                    icon={ListChecks}
                    iconColor="text-muted-foreground"
                    formattedValue={formatNumber(batch.total_rows)}
                />
                <KpiCard
                    title={t('data_migration.ui.staging.valid_rows')}
                    icon={CheckCircle2}
                    iconColor="text-muted-foreground"
                    valueClassName="text-success"
                    formattedValue={formatNumber(batch.valid_rows)}
                />
                <KpiCard
                    title={t('data_migration.ui.staging.invalid_rows')}
                    icon={XCircle}
                    iconColor="text-muted-foreground"
                    valueClassName={
                        hasInvalid ? 'text-destructive-foreground' : undefined
                    }
                    formattedValue={formatNumber(batch.invalid_rows)}
                />
            </div>

            <PageBanner
                tone={hasInvalid ? 'warning' : 'success'}
                title={
                    hasInvalid
                        ? t('data_migration.ui.staging.has_invalid', {
                              count: formatNumber(batch.invalid_rows),
                          })
                        : t('data_migration.ui.staging.all_valid')
                }
            />

            <Tabs
                value={filter}
                onValueChange={(value) => {
                    setFilter(value as RowFilter);
                    setPage(1);
                }}
            >
                <TabsList>
                    {(['all', 'valid', 'invalid'] as const).map((value) => (
                        <TabsTrigger
                            key={value}
                            value={value}
                            data-testid={`row-filter-${value}`}
                        >
                            {t(`data_migration.ui.staging.filter_${value}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
            </Tabs>

            <div className="hidden rounded-xl bg-card md:block">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-20 text-right">
                                {t('data_migration.ui.staging.column_row')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.staging.column_status')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.staging.column_data')}
                            </TableHead>
                            <TableHead>
                                {t('data_migration.ui.staging.column_errors')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {data.length === 0 ? (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-8 text-center text-sm text-muted-foreground"
                                >
                                    {t('data_migration.ui.staging.no_rows')}
                                </TableCell>
                            </TableRow>
                        ) : (
                            data.map((row) => (
                                <TableRow
                                    key={row.ulid}
                                    data-testid={`staging-row-${row.row_number}`}
                                    data-status={row.status}
                                >
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(row.row_number)}
                                    </TableCell>
                                    <TableCell>
                                        <RowStatusBadge status={row.status} />
                                    </TableCell>
                                    <TableCell className="max-w-xs">
                                        <RowPreview
                                            row={row}
                                            fields={fieldNames}
                                        />
                                    </TableCell>
                                    <TableCell className="whitespace-normal">
                                        <RowErrors
                                            row={row}
                                            testId={`row-errors-${row.row_number}`}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                </Table>
            </div>

            <div className="grid gap-2 md:hidden">
                {data.length === 0 ? (
                    <p className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                        {t('data_migration.ui.staging.no_rows')}
                    </p>
                ) : (
                    data.map((row) => (
                        <article
                            key={row.ulid}
                            className="min-w-0 space-y-1.5 rounded-xl bg-card p-4"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-sm font-medium tabular-nums">
                                    #{formatNumber(row.row_number)}
                                </span>
                                <RowStatusBadge status={row.status} />
                            </div>
                            <RowPreview row={row} fields={fieldNames} />
                            <RowErrors row={row} />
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
                    disabled={rows.isLoading}
                />
            )}

            <div className="flex flex-wrap justify-end gap-2">
                {canEdit && (
                    <Button variant="secondary" onClick={onBackToMapping}>
                        {t('data_migration.ui.staging.restage')}
                    </Button>
                )}
                <Button onClick={onContinue} data-testid="continue-to-dry-run">
                    {t('data_migration.ui.staging.continue')}
                </Button>
            </div>
        </div>
    );
}
