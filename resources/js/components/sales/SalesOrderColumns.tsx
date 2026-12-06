'use client';

import { SalesOrderRowActions } from '@/components/sales/SalesOrderRowActions';
import { SalesOrder } from '@/types/sales-order';
import { createSelectColumn } from '@/utils/columns';
import {
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createDueDateDetail,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const salesOrderColumns: ColumnDef<SalesOrder>[] = [
    createSelectColumn<SalesOrder>(),
    ...createDocumentColumns<SalesOrder>({
        number: {
            accessorKey: 'order_number',
            label: {
                key: 'column.order_number',
                fallback: 'Order Number',
            },
        },
        party: createPartyRelation<SalesOrder>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<SalesOrder>()],
        date: {
            accessorKey: 'order_date',
            label: {
                key: 'column.order_date',
                fallback: 'Order Date',
            },
        },
        extraDetails: [
            {
                ...createDueDateDetail<SalesOrder>(),
                accessorKey: 'expected_delivery_date' as keyof SalesOrder,
                label: {
                    key: 'column.expected_delivery_date',
                    fallback: 'Expected Delivery',
                },
            },
        ],
        currency: true,
        status: createDocumentStatus<SalesOrder>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
    }),
    createCustomActionsColumn<SalesOrder>((item, meta) => (
        <SalesOrderRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
