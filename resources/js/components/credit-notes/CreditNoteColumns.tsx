'use client';

import { CreditNoteRowActions } from '@/components/credit-notes/CreditNoteRowActions';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import { CreditNote } from '@/types/credit-note';
import { type CustomTableMeta, createSelectColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { createDocumentColumns } from '@/utils/mobile-card-meta';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

export const creditNoteColumns: ColumnDef<CreditNote>[] = [
    createSelectColumn<CreditNote>(),
    ...createDocumentColumns<CreditNote>({
        number: {
            accessorKey: 'credit_note_number',
            label: {
                key: 'column.credit_note_number',
                fallback: 'Credit Note Number',
            },
        },
        party: {
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            render: (row) => <div>{row.customer?.name ?? '-'}</div>,
        },
        leadingDetails: [
            {
                kind: 'text',
                accessorKey: 'branch',
                label: { key: 'column.branch', fallback: 'Branch' },
                mobile: 'detail',
                render: (row) => <div>{row.branch?.name ?? '-'}</div>,
            },
        ],
        date: {
            accessorKey: 'credit_note_date',
            label: {
                key: 'column.credit_note_date',
                fallback: 'Credit Note Date',
            },
        },
        extraDetails: [
            {
                kind: 'badge',
                accessorKey: 'reason',
                label: { key: 'column.reason', fallback: 'Reason' },
                mobile: 'detail',
                render: (row) => (
                    <Badge variant="outline">
                        {formatStatusLabel(row.reason)}
                    </Badge>
                ),
            },
        ],
        status: {
            accessorKey: 'status',
            label: { key: 'column.status', fallback: 'Status' },
        },
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
            render: (row) => (
                <div className="text-right">
                    {formatCurrencyByRegionalSettings(row.grand_total, {
                        locale: FORMAT_LOCALE,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </div>
            ),
        },
    }),
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<CreditNote>
                | undefined;
            return (
                <CreditNoteRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
