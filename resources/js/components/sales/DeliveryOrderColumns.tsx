'use client';

import { DeliveryOrderRowActions } from '@/components/sales/DeliveryOrderRowActions';
import { DeliveryOrder } from '@/types/delivery-order';
import { createSelectColumn } from '@/utils/columns';
import {
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const deliveryOrderColumns: ColumnDef<DeliveryOrder>[] = [
    createSelectColumn<DeliveryOrder>(),
    ...createDocumentColumns<DeliveryOrder>({
        number: {
            accessorKey: 'delivery_number',
            label: {
                key: 'column.delivery_number',
                fallback: 'Delivery Number',
            },
        },
        party: createPartyRelation<DeliveryOrder>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<DeliveryOrder>()],
        date: {
            accessorKey: 'delivery_date',
            label: {
                key: 'column.delivery_date',
                fallback: 'Delivery Date',
            },
        },
        status: createDocumentStatus<DeliveryOrder>(),
        total: {
            accessorKey: 'total_cogs',
            label: { key: 'column.cogs_amount', fallback: 'COGS' },
        },
    }),
    createCustomActionsColumn<DeliveryOrder>((item, meta) => (
        <DeliveryOrderRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
