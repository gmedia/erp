'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useCutoverCandidateBatches,
    useDryRun,
} from '@/hooks/useDataMigration';
import type { MigrationBatch } from '@/types/data-migration';
import { formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import { useDataMigrationLabels } from './DataMigrationBadges';
import { DryRunReport } from './DryRunReport';
import {
    batchDisplayName,
    extractCutoverRejection,
    isFinancialEntity,
    isPreCommitStatus,
} from './data-migration-helpers';

export function DryRunReconciliationStep({
    batch,
    canRun,
    onContinue,
}: Readonly<{
    batch: MigrationBatch;
    canRun: boolean;
    onContinue: () => void;
}>) {
    const { t } = useTranslation();
    const { entityLabel } = useDataMigrationLabels();
    const financial = isFinancialEntity(batch.entity_type);
    const candidates = useCutoverCandidateBatches(financial);
    const dryRun = useDryRun();
    const [cutoverDate, setCutoverDate] = useState('');
    const [selected, setSelected] = useState<Set<string>>(
        () =>
            new Set([
                batch.ulid,
                ...(batch.dry_run_report?.batches ?? []).map(
                    (preview) => preview.batch_ulid,
                ),
            ]),
    );

    const report = dryRun.data ?? batch.dry_run_report;
    const rejection = extractCutoverRejection(dryRun.error);
    const editable = isPreCommitStatus(batch.status);
    const others = (candidates.data ?? []).filter(
        (candidate) => candidate.ulid !== batch.ulid,
    );

    const toggle = (ulid: string, checked: boolean) =>
        setSelected((current) => {
            const next = new Set(current);

            if (checked) {
                next.add(ulid);
            } else {
                next.delete(ulid);
            }

            return next;
        });

    const run = () => {
        if (financial) {
            dryRun.mutate({
                batch_ulids: [...selected],
                cutover_date: cutoverDate || undefined,
            });

            return;
        }

        dryRun.mutate({ ulid: batch.ulid });
    };

    return (
        <div className="space-y-4" data-testid="dry-run-step">
            <div className="space-y-4 rounded-xl bg-card p-4">
                <div className="space-y-1">
                    <h3 className="text-base font-semibold">
                        {t('data_migration.ui.dry_run.scope_title')}
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        {financial
                            ? t(
                                  'data_migration.ui.dry_run.scope_hint_financial',
                              )
                            : t('data_migration.ui.dry_run.scope_hint_master')}
                    </p>
                </div>

                {financial && (
                    <ul className="space-y-2" data-testid="dry-run-scope">
                        <li className="flex items-center gap-3">
                            <Checkbox
                                id="scope-current"
                                checked
                                disabled
                                aria-label={batchDisplayName(batch)}
                            />
                            <Label htmlFor="scope-current" className="min-w-0">
                                <span className="truncate">
                                    {batchDisplayName(batch)}
                                </span>
                                <span className="text-xs font-normal text-muted-foreground">
                                    {t(
                                        'data_migration.ui.dry_run.current_batch',
                                    )}
                                </span>
                            </Label>
                        </li>
                        {others.map((other) => (
                            <li
                                key={other.ulid}
                                className="flex items-center gap-3"
                            >
                                <Checkbox
                                    id={`scope-${other.ulid}`}
                                    checked={selected.has(other.ulid)}
                                    onCheckedChange={(checked) =>
                                        toggle(other.ulid, checked === true)
                                    }
                                    disabled={!editable || dryRun.isPending}
                                    data-testid={`scope-${other.ulid}`}
                                />
                                <Label
                                    htmlFor={`scope-${other.ulid}`}
                                    className="min-w-0 flex-wrap"
                                >
                                    <span className="truncate">
                                        {batchDisplayName(other)}
                                    </span>
                                    <span className="text-xs font-normal text-muted-foreground">
                                        {entityLabel(other.entity_type)} -{' '}
                                        {formatNumber(other.total_rows)}
                                    </span>
                                </Label>
                            </li>
                        ))}
                        {others.length === 0 && (
                            <li className="text-xs text-muted-foreground">
                                {t('data_migration.ui.dry_run.no_candidates')}
                            </li>
                        )}
                    </ul>
                )}

                {financial && (
                    <div className="max-w-xs space-y-1.5">
                        <Label>
                            {t('data_migration.ui.dry_run.cutover_date')}
                        </Label>
                        <FilterDatePicker
                            value={cutoverDate}
                            onChange={(event) =>
                                setCutoverDate(event.target.value)
                            }
                            disabled={!editable || dryRun.isPending}
                            testId="cutover-date"
                            align="start"
                        />
                        <p className="text-xs text-muted-foreground">
                            {t('data_migration.ui.dry_run.cutover_date_hint')}
                        </p>
                    </div>
                )}

                {editable && canRun && (
                    <div className="flex justify-end">
                        <Button
                            onClick={run}
                            disabled={dryRun.isPending}
                            data-testid="run-dry-run"
                        >
                            {dryRun.isPending
                                ? t('data_migration.ui.dry_run.running')
                                : t('data_migration.ui.dry_run.run')}
                        </Button>
                    </div>
                )}
            </div>

            {rejection && (
                <PageBanner tone="destructive" title={rejection.message} />
            )}

            {report ? (
                <DryRunReport report={report} />
            ) : (
                <p className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                    {t('data_migration.ui.dry_run.no_report')}
                </p>
            )}

            {report?.commit_ready && (
                <div className="flex justify-end">
                    <Button
                        onClick={onContinue}
                        data-testid="continue-to-commit"
                    >
                        {t('data_migration.ui.dry_run.continue')}
                    </Button>
                </div>
            )}
        </div>
    );
}
