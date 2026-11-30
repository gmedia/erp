'use client';

import { ApPaymentRowActions } from '@/components/ap-payments/ApPaymentRowActions';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import { ApPayment } from '@/types/ap-payment';
import { type CustomTableMeta, createSelectColumn } from '@/utils/columns';
import { createDocumentColumns } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const apPaymentColumns: ColumnDef<ApPayment>[] = [
    createSelectColumn<ApPayment>(),
    ...createDocumentColumns<ApPayment>({
        number: {
            accessorKey: 'payment_number',
            label: {
                key: 'column.payment_number',
                fallback: 'Payment Number',
            },
        },
        party: {
            accessorKey: 'supplier',
            label: { key: 'column.supplier', fallback: 'Supplier' },
            render: (row) => <div>{row.supplier?.name ?? '-'}</div>,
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
            accessorKey: 'payment_date',
            label: { key: 'column.payment_date', fallback: 'Payment Date' },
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
                | CustomTableMeta<ApPayment>
                | undefined;
            return (
                <ApPaymentRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
