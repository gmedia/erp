'use client';

import { CustomerInvoiceRowActions } from '@/components/customer-invoices/CustomerInvoiceRowActions';
import { CustomerInvoice } from '@/types/customer-invoice';
import { type CustomTableMeta, createSelectColumn } from '@/utils/columns';
import { createDocumentColumns } from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const customerInvoiceColumns: ColumnDef<CustomerInvoice>[] = [
    createSelectColumn<CustomerInvoice>(),
    ...createDocumentColumns<CustomerInvoice>({
        number: {
            accessorKey: 'invoice_number',
            label: {
                key: 'column.invoice_number',
                fallback: 'Invoice Number',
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
            accessorKey: 'invoice_date',
            label: { key: 'column.invoice_date', fallback: 'Invoice Date' },
        },
        extraDetails: [
            {
                kind: 'date',
                accessorKey: 'due_date',
                label: { key: 'column.due_date', fallback: 'Due Date' },
                mobile: 'detail',
            },
        ],
        currency: true,
        status: {
            accessorKey: 'status',
            label: { key: 'column.status', fallback: 'Status' },
        },
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
        trailingDetails: [
            {
                kind: 'amount',
                accessorKey: 'amount_due',
                label: { key: 'column.amount_due', fallback: 'Amount Due' },
                mobile: 'detail',
            },
        ],
    }),
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<CustomerInvoice>
                | undefined;
            return (
                <CustomerInvoiceRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
