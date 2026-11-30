'use client';

import { CustomerInvoiceRowActions } from '@/components/customer-invoices/CustomerInvoiceRowActions';
import { CustomerInvoice } from '@/types/customer-invoice';
import { createSelectColumn } from '@/utils/columns';
import {
    createAmountDetail,
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createDueDateDetail,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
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
        party: createPartyRelation<CustomerInvoice>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<CustomerInvoice>()],
        date: {
            accessorKey: 'invoice_date',
            label: { key: 'column.invoice_date', fallback: 'Invoice Date' },
        },
        extraDetails: [createDueDateDetail<CustomerInvoice>()],
        currency: true,
        status: createDocumentStatus<CustomerInvoice>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
        trailingDetails: [
            createAmountDetail<CustomerInvoice>({
                accessorKey: 'amount_due',
                label: { key: 'column.amount_due', fallback: 'Amount Due' },
                mobile: 'detail',
            }),
        ],
    }),
    createCustomActionsColumn<CustomerInvoice>((item, meta) => (
        <CustomerInvoiceRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
