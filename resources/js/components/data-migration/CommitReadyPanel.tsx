'use client';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { MigrationBatch } from '@/types/data-migration';
import { formatDate, formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import { useDataMigrationLabels } from './DataMigrationBadges';
import { batchDisplayName } from './data-migration-helpers';

export function CommitReadyPanel({
    batch,
    canCommit,
    isPending,
    onConfirm,
}: Readonly<{
    batch: MigrationBatch;
    canCommit: boolean;
    isPending: boolean;
    onConfirm: (commitSet: string[]) => void;
}>) {
    const { t } = useTranslation();
    const { entityLabel } = useDataMigrationLabels();
    const [confirmOpen, setConfirmOpen] = useState(false);

    const report = batch.dry_run_report;
    const previews = report?.batches ?? [];
    const commitSet = previews.map((preview) => preview.batch_ulid);

    return (
        <section className="space-y-3 rounded-xl bg-card p-4">
            <div className="space-y-1">
                <h3 className="text-base font-semibold">
                    {t('data_migration.ui.commit.ready_title')}
                </h3>
                <p className="text-sm text-muted-foreground">
                    {t('data_migration.ui.commit.ready_body', {
                        date: formatDate(report?.cutover_date),
                    })}
                </p>
            </div>
            <ul className="space-y-1 text-sm" data-testid="commit-set">
                {previews.map((preview) => (
                    <li
                        key={preview.batch_ulid}
                        className="flex flex-wrap items-center justify-between gap-2"
                    >
                        <span className="min-w-0 truncate">
                            {preview.name ?? preview.batch_ulid}
                            <span className="text-muted-foreground">
                                {' '}
                                - {entityLabel(preview.entity_type)}
                            </span>
                        </span>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {formatNumber(preview.valid_rows)}
                        </span>
                    </li>
                ))}
            </ul>
            {canCommit ? (
                <div className="flex justify-end">
                    <Button
                        onClick={() => setConfirmOpen(true)}
                        disabled={isPending}
                        data-testid="commit-cutover"
                    >
                        {isPending
                            ? t('data_migration.ui.commit.running')
                            : t('data_migration.ui.commit.action')}
                    </Button>
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {t('data_migration.ui.commit.no_permission')}
                </p>
            )}

            <AlertDialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <AlertDialogContent data-testid="commit-dialog">
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('data_migration.ui.commit.confirm_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('data_migration.ui.commit.confirm_body', {
                                count: String(Math.max(commitSet.length, 1)),
                                name: batchDisplayName(batch),
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                setConfirmOpen(false);
                                onConfirm(
                                    commitSet.length > 0
                                        ? commitSet
                                        : [batch.ulid],
                                );
                            }}
                            data-testid="confirm-commit"
                        >
                            {t('data_migration.ui.commit.confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </section>
    );
}
