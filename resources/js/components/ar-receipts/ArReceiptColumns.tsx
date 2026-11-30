'use client';

import { ArReceiptRowActions } from '@/components/ar-receipts/ArReceiptRowActions';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import { ArReceipt } from '@/types/ar-receipt';
import { type CustomTableMeta, createSelectColumn } from '@/utils/columns';
import { createDocumentColumns } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const arReceiptColumns: ColumnDef<ArReceipt>[] = [
    createSelectColumn<ArReceipt>(),
    ...createDocumentColumns<ArReceipt>({
        number: {
            accessorKey: 'receipt_number',
            label: {
                key: 'column.receipt_number',
                fallback: 'Receipt Number',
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
            accessorKey: 'receipt_date',
            label: { key: 'column.receipt_date', fallback: 'Receipt Date' },
        },
        extraDetails: [
            {
                kind: 'badge',
                accessorKey: 'payment_method',
                label: {
                    key: 'column.payment_method',
                    fallback: 'Payment Method',
                },
                mobile: 'detail',
                render: (row) => (
                    <Badge variant="outline">
                        {formatStatusLabel(row.payment_method)}
                    </Badge>
                ),
            },
        ],
        currency: true,
        status: {
            accessorKey: 'status',
            label: { key: 'column.status', fallback: 'Status' },
        },
        total: {
            accessorKey: 'total_amount',
            label: { key: 'column.total_amount', fallback: 'Total Amount' },
        },
        trailingDetails: [
            {
                kind: 'amount',
                accessorKey: 'total_unallocated',
                label: { key: 'column.unallocated', fallback: 'Unallocated' },
                mobile: 'hidden',
            },
        ],
    }),
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<ArReceipt>
                | undefined;
            return (
                <ArReceiptRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
