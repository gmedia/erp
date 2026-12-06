'use client';

import { SalesReturnRowActions } from '@/components/sales/SalesReturnRowActions';
import { SalesReturn } from '@/types/sales-return';
import { createSelectColumn } from '@/utils/columns';
import {
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { ColumnDef } from '@tanstack/react-table';

export const salesReturnColumns: ColumnDef<SalesReturn>[] = [
    createSelectColumn<SalesReturn>(),
    ...createDocumentColumns<SalesReturn>({
        number: {
            accessorKey: 'return_number',
            label: {
                key: 'column.sales_return_number',
                fallback: 'Return Number',
            },
        },
        party: createPartyRelation<SalesReturn>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<SalesReturn>()],
        date: {
            accessorKey: 'return_date',
            label: {
                key: 'column.return_date',
                fallback: 'Return Date',
            },
        },
        status: createDocumentStatus<SalesReturn>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
    }),
    createCustomActionsColumn<SalesReturn>((item, meta) => (
        <SalesReturnRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
