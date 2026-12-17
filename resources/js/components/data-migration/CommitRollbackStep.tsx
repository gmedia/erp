'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/i18n-context';
import {
    COMMIT_POLL_MS,
    useCommitCutover,
    useMigrationRows,
    useRollbackCutover,
} from '@/hooks/useDataMigration';
import type { MigrationBatch } from '@/types/data-migration';
import { formatDateTime, formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import { CommitReadyPanel } from './CommitReadyPanel';
import { RejectionAlert } from './RejectionAlert';
import {
    RollbackConfirmDialog,
    type RollbackScope,
} from './RollbackConfirmDialog';
import {
    extractCutoverRejection,
    isFinancialEntity,
} from './data-migration-helpers';
import { isZeroDecimal } from './data-migration-math';

const KNOWN_STATUSES = [
    'validated',
    'committing',
    'failed',
    'committed',
    'rolled_back',
];

export function CommitRollbackStep({
    batch,
    canCommit,
    canRollback,
}: Readonly<{
    batch: MigrationBatch;
    canCommit: boolean;
    canRollback: boolean;
}>) {
    const { t } = useTranslation();
    const commit = useCommitCutover();
    const rollback = useRollbackCutover();
    const [rollbackOpen, setRollbackOpen] = useState(false);

    const committing = batch.status === 'committing';
    const committedRows = useMigrationRows(
        committing ? batch.ulid : null,
        { page: 1, per_page: 1, status: 'committed' },
        { refetchInterval: committing ? COMMIT_POLL_MS : false },
    );
    const committedCount = committedRows.data?.meta.total ?? 0;
    const percent =
        batch.valid_rows > 0
            ? Math.min(
                  100,
                  Math.round((committedCount / batch.valid_rows) * 100),
              )
            : 0;
    const rejection = extractCutoverRejection(commit.error ?? rollback.error);
    const clearingNet = Object.entries(
        batch.metadata.commit?.clearing_39900_net_by_branch ?? {},
    );
    const clearingZero = clearingNet.every(([, value]) => isZeroDecimal(value));

    const confirmCommit = (commitSet: string[]) =>
        commit.mutate(
            isFinancialEntity(batch.entity_type)
                ? { batch_ulids: commitSet }
                : { master_ulid: batch.ulid },
        );

    const confirmRollback = (scope: RollbackScope) =>
        rollback.mutate(
            {
                batch_ulids:
                    scope === 'group'
                        ? (batch.metadata.commit?.batch_ulids ?? [batch.ulid])
                        : [batch.ulid],
            },
            { onSuccess: () => setRollbackOpen(false) },
        );

    return (
        <div className="space-y-4" data-testid="commit-step">
            {rejection && <RejectionAlert rejection={rejection} />}

            {batch.status === 'validated' && (
                <CommitReadyPanel
                    batch={batch}
                    canCommit={canCommit}
                    isPending={commit.isPending}
                    onConfirm={confirmCommit}
                />
            )}

            {committing && (
                <section
                    className="space-y-2 rounded-xl bg-card p-4"
                    data-testid="commit-progress"
                >
                    <p className="text-sm font-medium">
                        {t('data_migration.ui.commit.in_progress')}
                    </p>
                    <Progress
                        value={percent}
                        aria-label={t('data_migration.ui.commit.in_progress')}
                    />
                    <p className="text-xs text-muted-foreground tabular-nums">
                        {t('data_migration.ui.commit.progress', {
                            done: formatNumber(committedCount),
                            total: formatNumber(batch.valid_rows),
                        })}
                    </p>
                </section>
            )}

            {batch.status === 'failed' && (
                <PageBanner
                    tone="destructive"
                    title={t('data_migration.ui.commit.failed_title')}
                >
                    {batch.metadata.commit_failure?.message ??
                        t('data_migration.ui.commit.failed_body')}
                </PageBanner>
            )}

            {batch.status === 'committed' && (
                <section className="space-y-3 rounded-xl bg-card p-4">
                    <PageBanner
                        tone="success"
                        title={t('data_migration.ui.commit.done_title')}
                    >
                        {t('data_migration.ui.commit.done_body', {
                            date: formatDateTime(batch.committed_at),
                        })}
                    </PageBanner>
                    {clearingNet.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <span className="text-muted-foreground">
                                {t('data_migration.ui.commit.clearing_after')}
                            </span>
                            <Badge
                                variant={
                                    clearingZero
                                        ? 'success'
                                        : 'destructive-soft'
                                }
                                data-testid="post-commit-clearing"
                            >
                                {clearingZero
                                    ? t(
                                          'data_migration.ui.commit.clearing_zero',
                                      )
                                    : t(
                                          'data_migration.ui.commit.clearing_nonzero',
                                      )}
                            </Badge>
                        </div>
                    )}
                    {canRollback && (
                        <div className="flex justify-end">
                            <Button
                                variant="destructive-soft"
                                onClick={() => setRollbackOpen(true)}
                                data-testid="open-rollback"
                            >
                                {t('data_migration.ui.rollback.action')}
                            </Button>
                        </div>
                    )}
                </section>
            )}

            {batch.status === 'rolled_back' && (
                <PageBanner
                    tone="info"
                    title={t('data_migration.ui.rollback.done_title')}
                >
                    {t('data_migration.ui.rollback.done_body', {
                        date: formatDateTime(batch.rolled_back_at),
                    })}
                    {rollback.data &&
                        rollback.data.reversal_journals.length > 0 && (
                            <span data-testid="reversal-journals">
                                {' '}
                                {rollback.data.reversal_journals
                                    .map((journal) => journal.entry_number)
                                    .join(', ')}
                            </span>
                        )}
                </PageBanner>
            )}

            {!KNOWN_STATUSES.includes(batch.status) && (
                <PageBanner
                    tone="warning"
                    title={t('data_migration.ui.commit.not_ready')}
                />
            )}

            <RollbackConfirmDialog
                open={rollbackOpen}
                onOpenChange={setRollbackOpen}
                batch={batch}
                isPending={rollback.isPending}
                onConfirm={confirmRollback}
            />
        </div>
    );
}
