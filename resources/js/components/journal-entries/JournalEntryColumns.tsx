'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { type JournalEntry } from '@/types/journal-entry';
import {
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
    type CustomTableMeta,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { type ColumnDef } from '@tanstack/react-table';

export const journalEntryColumns: ColumnDef<JournalEntry>[] = [
    createSelectColumn<JournalEntry>(),
    createTextColumn<JournalEntry>({
        accessorKey: 'entry_number',
        label: { key: 'column.entry_number', fallback: 'Entry Number' },
        primary: true,
        enableSorting: true,
        mobile: 'title',
    }),
    {
        accessorKey: 'entry_date',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.date', fallback: 'Date' },
        },
        ...createSortingHeader({ key: 'column.date', fallback: 'Date' }),
        cell: ({ row }) =>
            formatDateByRegionalSettings(row.getValue('entry_date') as string),
    },
    {
        accessorKey: 'description',
        meta: {
            mobile: 'subtitle',
            mobileLabel: {
                key: 'column.description',
                fallback: 'Description',
            },
        },
        ...createSortingHeader({
            key: 'column.description',
            fallback: 'Description',
        }),
        cell: ({ row }) => {
            const text = row.original.description || '-';
            return (
                <div
                    className="w-full max-w-[32rem] min-w-40 truncate"
                    title={text}
                >
                    {text}
                </div>
            );
        },
    },
    createTextColumn<JournalEntry>({
        accessorKey: 'reference',
        label: { key: 'column.reference', fallback: 'Reference' },
        mobile: 'detail',
    }),
    {
        accessorKey: 'total_debit',
        meta: {
            numeric: true,
            mobile: 'amount',
            mobileCardVisible: true,
            mobileLabel: {
                key: 'column.total_amount',
                fallback: 'Total Amount',
            },
        },
        ...createSortingHeader(
            {
                key: 'column.total_amount',
                fallback: 'Total Amount',
            },
            { align: 'right' },
        ),
        cell: ({ row }) => {
            const amount = Number.parseFloat(row.getValue('total_debit'));
            return (
                <div className="text-right font-medium tabular-nums">
                    {formatCurrencyByRegionalSettings(amount, {
                        locale: FORMAT_LOCALE,
                    })}
                </div>
            );
        },
    },
    {
        accessorKey: 'status',
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: ({ row }) => {
            return (
                <StatusBadgeLabel
                    status={row.getValue('status') as string | null | undefined}
                />
            );
        },
    },
    {
        id: 'actions',
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as CustomTableMeta<JournalEntry>;
            const item = row.original;
            const isDraft = item.status === 'draft';
            return (
                <GenericActions
                    item={item}
                    onView={meta?.onView}
                    onEdit={isDraft ? meta?.onEdit : undefined}
                    onDelete={isDraft ? meta?.onDelete : undefined}
                />
            );
        },
    },
];
