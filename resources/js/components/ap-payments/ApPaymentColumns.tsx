'use client';

import { ApPaymentRowActions } from '@/components/ap-payments/ApPaymentRowActions';
import { ApPayment } from '@/types/ap-payment';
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
        party: createPartyRelation<ApPayment>({
            accessorKey: 'supplier',
            label: { key: 'column.supplier', fallback: 'Supplier' },
            party: (row) => row.supplier,
        }),
        leadingDetails: [createBranchDetail<ApPayment>()],
        date: {
            accessorKey: 'payment_date',
            label: { key: 'column.payment_date', fallback: 'Payment Date' },
        },
        extraDetails: [createPaymentMethodDetail<ApPayment>()],
        currency: true,
        status: createDocumentStatus<ApPayment>(),
        total: {
            accessorKey: 'total_amount',
            label: { key: 'column.total_amount', fallback: 'Total Amount' },
        },
        trailingDetails: [
            createAmountDetail<ApPayment>({
                accessorKey: 'total_unallocated',
                label: { key: 'column.unallocated', fallback: 'Unallocated' },
                mobile: 'hidden',
            }),
        ],
    }),
    createCustomActionsColumn<ApPayment>((item, meta) => (
        <ApPaymentRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
