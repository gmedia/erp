'use client';

import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { statusBadgeVariant } from '@/lib/status-badge';
import { type BudgetRevision } from '@/types/budget';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

interface BudgetRevisionDetailDialogProps {
    revision: BudgetRevision | null;
    onClose: () => void;
}

function signedCurrency(value: string): string {
    const numeric = Number(value);

    return `${numeric > 0 ? '+' : ''}${formatCurrency(value)}`;
}

export function BudgetRevisionDetailDialog({
    revision,
    onClose,
}: Readonly<BudgetRevisionDetailDialogProps>) {
    const { t } = useTranslation();

    if (revision === null) {
        return null;
    }

    return (
        <ViewModalShell
            open
            onClose={onClose}
            title={t('budgets.revision.detail_title')}
            description={revision.budget?.name ?? ''}
            contentClassName="sm:max-w-4xl"
        >
            <div className="space-y-4 py-2">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <ViewField
                        label={t('budgets.revision.column_revision')}
                        value={`#${revision.revision_number}`}
                    />
                    <ViewField
                        label={t('budgets.revision.column_status')}
                        value={
                            <Badge
                                variant={statusBadgeVariant(revision.status)}
                            >
                                {t(
                                    `budgets.revision.status.${revision.status}`,
                                )}
                            </Badge>
                        }
                    />
                    <ViewField
                        label={t('budgets.revision.previous_total')}
                        value={formatCurrency(revision.previous_total_amount)}
                    />
                    <ViewField
                        label={t('budgets.revision.new_total')}
                        value={formatCurrency(revision.new_total_amount)}
                    />
                    <ViewField
                        label={t('budgets.revision.total_delta')}
                        value={signedCurrency(revision.delta_amount)}
                    />
                    <ViewField
                        label={t('budgets.revision.column_requested_by')}
                        value={revision.requested_by?.name ?? '-'}
                    />
                    <ViewField
                        label={t('budgets.revision.column_reason')}
                        value={revision.reason}
                        className="sm:col-span-2"
                    />
                    {revision.reviewed_by && (
                        <>
                            <ViewField
                                label={t('budgets.revision.column_reviewed_by')}
                                value={revision.reviewed_by.name}
                            />
                            <ViewField
                                label={t('budgets.revision.column_created_at')}
                                value={
                                    revision.reviewed_at
                                        ? formatDateTime(revision.reviewed_at)
                                        : '-'
                                }
                            />
                        </>
                    )}
                    {revision.review_notes && (
                        <ViewField
                            label={t('budgets.revision.review_notes')}
                            value={revision.review_notes}
                            className="sm:col-span-2"
                        />
                    )}
                </div>

                {(revision.lines ?? []).length > 0 && (
                    <div className="min-w-0 overflow-x-auto rounded-md border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('budgets.revision.line_account')}
                                    </TableHead>
                                    <TableHead className="text-right tabular-nums">
                                        {t('budgets.revision.line_previous')}
                                    </TableHead>
                                    <TableHead className="text-right tabular-nums">
                                        {t('budgets.revision.line_new_amount')}
                                    </TableHead>
                                    <TableHead className="text-right tabular-nums">
                                        {t('budgets.revision.line_delta')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {(revision.lines ?? []).map((line) => (
                                    <TableRow key={line.id}>
                                        <TableCell>
                                            {line.account
                                                ? `${line.account.code} - ${line.account.name}`
                                                : `#${line.account_id}`}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(
                                                line.previous_amount,
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(line.new_amount)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {signedCurrency(line.delta_amount)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </div>
        </ViewModalShell>
    );
}
