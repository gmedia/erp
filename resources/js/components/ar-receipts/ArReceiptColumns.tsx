'use client';

import { ArReceiptRowActions } from '@/components/ar-receipts/ArReceiptRowActions';
import { ArReceipt } from '@/types/ar-receipt';
import { createSelectColumn } from '@/utils/columns';
import {
    createAmountDetail,
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createPartyRelation,
    createPaymentMethodDetail,
} from '@/utils/mobile-card-meta';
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
        party: createPartyRelation<ArReceipt>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<ArReceipt>()],
        date: {
            accessorKey: 'receipt_date',
            label: { key: 'column.receipt_date', fallback: 'Receipt Date' },
        },
        extraDetails: [createPaymentMethodDetail<ArReceipt>()],
        currency: true,
        status: createDocumentStatus<ArReceipt>(),
        total: {
            accessorKey: 'total_amount',
            label: { key: 'column.total_amount', fallback: 'Total Amount' },
        },
        trailingDetails: [
            createAmountDetail<ArReceipt>({
                accessorKey: 'total_unallocated',
                label: { key: 'column.unallocated', fallback: 'Unallocated' },
                mobile: 'hidden',
            }),
        ],
    }),
    createCustomActionsColumn<ArReceipt>((item, meta) => (
        <ArReceiptRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
