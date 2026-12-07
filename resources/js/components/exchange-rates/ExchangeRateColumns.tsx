'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxRateTypeBadge } from '@/components/fx/FxStatusBadge';
import { branchLabel, formatRate } from '@/components/fx/fx-helpers';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export interface ExchangeRate {
    id: number;
    ulid: string;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    from_currency: string;
    to_currency: string;
    rate_type: string;
    rate: string;
    effective_from: string;
    effective_to: string | null;
    source: string | null;
    notes: string | null;
}

export type ExchangeRateColumnActions = {
    canEdit: (item: ExchangeRate) => boolean;
    canDelete: (item: ExchangeRate) => boolean;
    onEdit: (item: ExchangeRate) => void;
    onDelete: (item: ExchangeRate) => void;
    globalLabel: string;
};

export function createExchangeRateColumns(
    actions: ExchangeRateColumnActions,
): ColumnDef<ExchangeRate>[] {
    return [
        createTextColumn<ExchangeRate>({
            accessorKey: 'from_currency',
            label: { key: 'fx.column.from_currency', fallback: 'From' },
            mobile: 'title',
        }),
        createTextColumn<ExchangeRate>({
            accessorKey: 'to_currency',
            label: { key: 'fx.column.to_currency', fallback: 'To' },
            mobile: 'detail',
        }),
        {
            id: 'rate_type',
            accessorKey: 'rate_type',
            header: () => (
                <LabelText
                    label={{
                        key: 'fx.column.rate_type',
                        fallback: 'Rate Type',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'fx.column.rate_type',
                    fallback: 'Rate Type',
                },
                mobileLabel: {
                    key: 'fx.column.rate_type',
                    fallback: 'Rate Type',
                },
                mobile: 'subtitle',
            },
            cell: ({ row }) => (
                <FxRateTypeBadge rateType={row.original.rate_type} />
            ),
        },
        {
            id: 'rate',
            accessorKey: 'rate',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.rate', fallback: 'Rate' }}
                />
            ),
            meta: {
                headerLabel: { key: 'fx.column.rate', fallback: 'Rate' },
                mobileLabel: { key: 'fx.column.rate', fallback: 'Rate' },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {formatRate(row.original.rate)}
                </span>
            ),
        },
        {
            id: 'validity',
            accessorKey: 'effective_from',
            header: () => (
                <LabelText
                    label={{
                        key: 'fx.column.validity',
                        fallback: 'Valid Period',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'fx.column.validity',
                    fallback: 'Valid Period',
                },
                mobileLabel: {
                    key: 'fx.column.validity',
                    fallback: 'Valid Period',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {row.original.effective_from}
                    {' – '}
                    {row.original.effective_to ?? '∞'}
                </span>
            ),
        },
        {
            id: 'branch',
            accessorFn: (row) => row.branch?.name ?? '',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.branch', fallback: 'Branch' }}
                />
            ),
            meta: {
                headerLabel: { key: 'fx.column.branch', fallback: 'Branch' },
                mobileLabel: { key: 'fx.column.branch', fallback: 'Branch' },
                mobile: 'detail',
            },
            cell: ({ row }) =>
                branchLabel(row.original.branch, actions.globalLabel),
        },
        createActionsColumn<ExchangeRate>({
            onEdit: actions.onEdit,
            onDelete: actions.onDelete,
            canEdit: actions.canEdit,
            canDelete: actions.canDelete,
        }),
    ];
}
