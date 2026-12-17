'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { CutoverDryRunReport } from '@/types/data-migration';
import { formatDate, formatDateTime, formatNumber } from '@/utils/formatters';
import type { ReactNode } from 'react';
import { BranchReconciliationTable } from './BranchReconciliationTable';
import { SubledgerBreakdown } from './SubledgerBreakdown';
import { formatAmount } from './data-migration-math';

function Metric({
    label,
    testId,
    children,
}: Readonly<{ label: string; testId?: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 space-y-0.5">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="truncate text-sm font-medium" data-testid={testId}>
                {children}
            </dd>
        </div>
    );
}

export function DryRunReport({
    report,
}: Readonly<{ report: CutoverDryRunReport }>) {
    const { t } = useTranslation();
    const period = report.period_check;

    return (
        <section
            className="space-y-4"
            data-testid="dry-run-report"
            data-commit-ready={String(report.commit_ready)}
        >
            <PageBanner
                tone={report.commit_ready ? 'success' : 'destructive'}
                title={
                    report.commit_ready
                        ? t('data_migration.ui.report.ready_title')
                        : t('data_migration.ui.report.blocked_title')
                }
            >
                {report.commit_ready
                    ? t('data_migration.ui.report.ready_body')
                    : t('data_migration.ui.report.blocked_body')}
            </PageBanner>

            <dl className="grid grid-cols-2 gap-4 rounded-xl bg-card p-4 lg:grid-cols-4">
                <Metric label={t('data_migration.ui.report.cutover_date')}>
                    {formatDate(report.cutover_date)}
                </Metric>
                <Metric label={t('data_migration.ui.report.fiscal_year')}>
                    {period.fiscal_year_name ?? '-'}
                </Metric>
                <Metric label={t('data_migration.ui.report.clearing_account')}>
                    {report.clearing_account
                        ? `${report.clearing_account.code} ${report.clearing_account.name}`
                        : '-'}
                </Metric>
                <Metric label={t('data_migration.ui.report.generated')}>
                    {formatDateTime(report.dry_run_at)}
                </Metric>
                <Metric label={t('data_migration.ui.report.total_debit')}>
                    <span className="tabular-nums">
                        {formatAmount(report.total_debit)}
                    </span>
                </Metric>
                <Metric label={t('data_migration.ui.report.total_credit')}>
                    <span className="tabular-nums">
                        {formatAmount(report.total_credit)}
                    </span>
                </Metric>
                <Metric label={t('data_migration.ui.report.balance')}>
                    <Badge
                        variant={
                            report.is_balanced ? 'success' : 'destructive-soft'
                        }
                        data-testid="journal-balance"
                    >
                        {report.is_balanced
                            ? t('data_migration.ui.report.balanced')
                            : t('data_migration.ui.report.unbalanced')}
                    </Badge>
                </Metric>
                <Metric label={t('data_migration.ui.report.error_rows')}>
                    <span className="tabular-nums">
                        {formatNumber(report.error_rows)}
                    </span>
                </Metric>
            </dl>

            {report.blocking_reasons.length > 0 && (
                <div
                    className="space-y-1.5 rounded-xl bg-destructive-soft p-4"
                    data-testid="blocking-reasons"
                >
                    <p className="text-sm font-semibold text-destructive-foreground">
                        {t('data_migration.ui.report.blocking_title')}
                    </p>
                    <ul className="space-y-1">
                        {report.blocking_reasons.map((reason, index) => (
                            <li
                                key={`${reason.code}-${index}`}
                                className="text-sm text-destructive-foreground"
                            >
                                {reason.message}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <div className="space-y-2">
                <h3 className="text-base font-semibold">
                    {t('data_migration.ui.report.branch_table_title')}
                </h3>
                <BranchReconciliationTable report={report} />
            </div>

            <SubledgerBreakdown report={report} />
        </section>
    );
}
