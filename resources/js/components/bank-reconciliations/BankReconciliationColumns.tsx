'use client';

import { Badge } from '@/components/ui/badge';
import { formatStatusLabel, statusBadgeVariant } from '@/lib/status-badge';
import { type BankReconciliation } from '@/types/bank-reconciliation';
import {
    createActionsColumn,
    createRowCurrencyAmountColumn,
    createSelectColumn,
    createSortingHeader,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { type ColumnDef } from '@tanstack/react-table';

export const bankReconciliationColumns: ColumnDef<BankReconciliation>[] = [
    createSelectColumn<BankReconciliation>(),
    {
        accessorKey: 'account_id',
        meta: {
            mobile: 'title',
            mobileLabel: { key: 'column.account', fallback: 'Account' },
        },
        ...createSortingHeader({ key: 'column.account', fallback: 'Account' }),
        cell: ({ row }) => {
            const account = row.original.account;
            return (
                <div>
                    <div>{account?.code}</div>
                    <div className="text-sm text-muted-foreground">
                        {account?.name}
                    </div>
                </div>
            );
        },
    },
    {
        accessorKey: 'period_start',
        meta: {
            mobile: 'detail',
            mobileLabel: {
                key: 'column.period_start',
                fallback: 'Period Start',
            },
        },
        ...createSortingHeader({
            key: 'column.period_start',
            fallback: 'Period Start',
        }),
        cell: ({ row }) =>
            formatDateByRegionalSettings(
                row.getValue('period_start') as string,
            ),
    },
    {
        accessorKey: 'period_end',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.period_end', fallback: 'Period End' },
        },
        ...createSortingHeader({
            key: 'column.period_end',
            fallback: 'Period End',
        }),
        cell: ({ row }) =>
            formatDateByRegionalSettings(row.getValue('period_end') as string),
    },
    createRowCurrencyAmountColumn<
        BankReconciliation & { currency?: string | null }
    >({
        accessorKey: 'statement_balance',
        label: {
            key: 'column.statement_balance',
            fallback: 'Statement Balance',
        },
        mobile: 'amount',
    }),
    createRowCurrencyAmountColumn<
        BankReconciliation & { currency?: string | null }
    >({
        accessorKey: 'book_balance',
        label: { key: 'column.book_balance', fallback: 'Book Balance' },
        mobile: 'hidden',
    }),
    createRowCurrencyAmountColumn<
        BankReconciliation & { currency?: string | null }
    >({
        accessorKey: 'difference',
        label: { key: 'column.difference', fallback: 'Difference' },
        mobile: 'detail',
    }),
    {
        accessorKey: 'status',
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: ({ row }) => {
            const status = row.getValue('status') as string;
            return (
                <Badge variant={statusBadgeVariant(status)}>
                    {formatStatusLabel(status)}
                </Badge>
            );
        },
    },
    createActionsColumn<BankReconciliation>(),
];
