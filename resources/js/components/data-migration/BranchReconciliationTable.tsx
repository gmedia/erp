'use client';

import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { CutoverDryRunReport } from '@/types/data-migration';
import {
    branchJournalTotals,
    formatAmount,
    isZeroDecimal,
} from './data-migration-math';

interface BranchRow {
    branchId: number;
    label: string;
    code: string | null;
    debit: string;
    credit: string;
    net: string;
    balanced: boolean;
    clearingZero: boolean;
}

function buildRows(
    report: CutoverDryRunReport,
    fallbackLabel: (id: number) => string,
): BranchRow[] {
    const totals = new Map(
        branchJournalTotals(report.simulated_journal_entries).map((item) => [
            item.branchId,
            item,
        ]),
    );
    const summaries = new Map(
        report.clearing_39900_summary.map((item) => [item.branch_id, item]),
    );
    const ids = [...new Set([...totals.keys(), ...summaries.keys()])].sort(
        (left, right) => left - right,
    );

    return ids.map((branchId) => {
        const total = totals.get(branchId);
        const summary = summaries.get(branchId);

        return {
            branchId,
            label: summary?.branch_name ?? fallbackLabel(branchId),
            code: summary?.branch_code ?? null,
            debit: total?.debit ?? '0.00',
            credit: total?.credit ?? '0.00',
            net: summary?.net_39900_balance ?? '0.00',
            balanced: total?.balanced ?? true,
            clearingZero: summary
                ? isZeroDecimal(summary.net_39900_balance)
                : true,
        };
    });
}

export function BranchReconciliationTable({
    report,
}: Readonly<{ report: CutoverDryRunReport }>) {
    const { t } = useTranslation();
    const rows = buildRows(report, (id) =>
        t('data_migration.ui.report.branch_fallback', { id: String(id) }),
    );
    const numeric = 'text-right tabular-nums';

    return (
        <div className="rounded-xl bg-card" data-testid="branch-reconciliation">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>
                            {t('data_migration.ui.report.column_branch')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('data_migration.ui.report.column_debit')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('data_migration.ui.report.column_credit')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('data_migration.ui.report.column_net')}
                        </TableHead>
                        <TableHead>
                            {t('data_migration.ui.report.column_state')}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.length === 0 ? (
                        <TableRow>
                            <TableCell
                                colSpan={5}
                                className="py-6 text-center text-sm text-muted-foreground"
                            >
                                {t('data_migration.ui.report.no_branches')}
                            </TableCell>
                        </TableRow>
                    ) : (
                        rows.map((row) => {
                            const ok = row.balanced && row.clearingZero;

                            return (
                                <TableRow
                                    key={row.branchId}
                                    data-testid={`branch-row-${row.branchId}`}
                                    data-balanced={String(row.balanced)}
                                    data-clearing-zero={String(
                                        row.clearingZero,
                                    )}
                                >
                                    <TableCell>
                                        <div className="space-y-0.5">
                                            <p className="font-medium">
                                                {row.label}
                                            </p>
                                            {row.code && (
                                                <p className="text-xs text-muted-foreground">
                                                    {row.code}
                                                </p>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell
                                        className={numeric}
                                        data-testid={`branch-debit-${row.branchId}`}
                                        data-value={row.debit}
                                    >
                                        {formatAmount(row.debit)}
                                    </TableCell>
                                    <TableCell
                                        className={numeric}
                                        data-testid={`branch-credit-${row.branchId}`}
                                        data-value={row.credit}
                                    >
                                        {formatAmount(row.credit)}
                                    </TableCell>
                                    <TableCell
                                        className={cn(
                                            numeric,
                                            'font-medium',
                                            !row.clearingZero &&
                                                'text-destructive-foreground',
                                        )}
                                        data-testid={`branch-clearing-${row.branchId}`}
                                        data-value={row.net}
                                    >
                                        {formatAmount(row.net)}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                ok
                                                    ? 'success'
                                                    : 'destructive-soft'
                                            }
                                        >
                                            {ok
                                                ? t(
                                                      'data_migration.ui.report.state_ok',
                                                  )
                                                : t(
                                                      row.balanced
                                                          ? 'data_migration.ui.report.state_clearing'
                                                          : 'data_migration.ui.report.state_unbalanced',
                                                  )}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                            );
                        })
                    )}
                </TableBody>
                <TableFooter>
                    <TableRow>
                        <TableCell className="font-medium">
                            {t('data_migration.ui.report.total')}
                        </TableCell>
                        <TableCell
                            className={cn(numeric, 'font-medium')}
                            data-testid="total-debit"
                            data-value={report.total_debit}
                        >
                            {formatAmount(report.total_debit)}
                        </TableCell>
                        <TableCell
                            className={cn(numeric, 'font-medium')}
                            data-testid="total-credit"
                            data-value={report.total_credit}
                        >
                            {formatAmount(report.total_credit)}
                        </TableCell>
                        <TableCell />
                        <TableCell />
                    </TableRow>
                </TableFooter>
            </Table>
        </div>
    );
}
