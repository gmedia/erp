'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency, formatDate } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import {
    statusLabel,
    type BlanketAgreement,
    type BlanketAgreementStatus,
} from './blanket-agreements-types';

const STATUS_VARIANT: Record<BlanketAgreementStatus, BadgeVariant> = {
    draft: 'neutral',
    active: 'success',
    exhausted: 'warning',
    expired: 'destructive-soft',
    closed: 'info',
};

export function BlanketAgreementStatusBadge({
    status,
}: Readonly<{ status: BlanketAgreementStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANT[status] ?? 'neutral'}>
            {statusLabel(t, status)}
        </Badge>
    );
}

export const blanketAgreementColumns: ColumnDef<BlanketAgreement>[] = [
    financeColumn<BlanketAgreement>({
        id: 'number',
        label: {
            key: 'blanket_agreements.ui.column.number',
            fallback: 'Number',
        },
        accessorKey: 'number',
        mobile: 'title',
        identity: true,
        cell: (agreement) => (
            <div className="min-w-0">
                <div className="font-medium text-foreground">
                    {agreement.number}
                </div>
                <div className="max-w-72 truncate text-xs text-muted-foreground">
                    {agreement.title}
                </div>
            </div>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'supplier',
        label: {
            key: 'blanket_agreements.ui.column.supplier',
            fallback: 'Supplier',
        },
        accessorFn: (agreement) => agreement.supplier?.name ?? '',
        mobile: 'subtitle',
        cell: (agreement) => (
            <div className="max-w-56 min-w-0">
                <div className="truncate">
                    {agreement.supplier?.name ?? '—'}
                </div>
                {agreement.branch?.name ? (
                    <div className="truncate text-xs text-muted-foreground">
                        {agreement.branch.name}
                    </div>
                ) : null}
            </div>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'period',
        label: {
            key: 'blanket_agreements.ui.column.period',
            fallback: 'Period',
        },
        accessorFn: (agreement) =>
            `${agreement.start_date} ${agreement.end_date}`,
        mobile: 'detail',
        cell: (agreement) => (
            <span className="text-xs whitespace-nowrap tabular-nums">
                {formatDate(agreement.start_date, { fallback: '—' })} -{' '}
                {formatDate(agreement.end_date, { fallback: '—' })}
            </span>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'max_amount',
        label: {
            key: 'blanket_agreements.ui.column.max_amount',
            fallback: 'Max Amount',
        },
        accessorKey: 'max_amount',
        mobile: 'detail',
        numeric: true,
        cell: (agreement) => (
            <span className="tabular-nums">
                {agreement.max_amount === null
                    ? '—'
                    : formatCurrency(agreement.max_amount, {
                          currency: agreement.currency_code,
                      })}
            </span>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'committed',
        label: {
            key: 'blanket_agreements.ui.column.committed',
            fallback: 'Committed',
        },
        accessorKey: 'committed_amount',
        mobile: 'detail',
        numeric: true,
        cell: (agreement) => (
            <span className="tabular-nums">
                {formatCurrency(agreement.committed_amount, {
                    currency: agreement.currency_code,
                })}
            </span>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'remaining',
        label: {
            key: 'blanket_agreements.ui.column.remaining',
            fallback: 'Remaining',
        },
        accessorKey: 'remaining_amount',
        mobile: 'detail',
        numeric: true,
        cell: (agreement) => (
            <span className="tabular-nums">
                {agreement.remaining_amount === null
                    ? '—'
                    : formatCurrency(agreement.remaining_amount, {
                          currency: agreement.currency_code,
                      })}
            </span>
        ),
    }),
    financeColumn<BlanketAgreement>({
        id: 'status',
        label: {
            key: 'blanket_agreements.ui.column.status',
            fallback: 'Status',
        },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (agreement) => (
            <BlanketAgreementStatusBadge status={agreement.status} />
        ),
    }),
    financeActionsColumn<BlanketAgreement>(),
];
