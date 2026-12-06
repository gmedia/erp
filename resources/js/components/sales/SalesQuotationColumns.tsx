'use client';

import { SalesQuotationRowActions } from '@/components/sales/SalesQuotationRowActions';
import { SalesQuotation } from '@/types/sales-quotation';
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

export const salesQuotationColumns: ColumnDef<SalesQuotation>[] = [
    createSelectColumn<SalesQuotation>(),
    ...createDocumentColumns<SalesQuotation>({
        number: {
            accessorKey: 'quotation_number',
            label: {
                key: 'column.quotation_number',
                fallback: 'Quotation Number',
            },
        },
        party: createPartyRelation<SalesQuotation>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<SalesQuotation>()],
        date: {
            accessorKey: 'quotation_date',
            label: {
                key: 'column.quotation_date',
                fallback: 'Quotation Date',
            },
        },
        extraDetails: [
            {
                ...createDueDateDetail<SalesQuotation>(),
                accessorKey: 'valid_until' as keyof SalesQuotation,
                label: {
                    key: 'column.valid_until',
                    fallback: 'Valid Until',
                },
            },
        ],
        currency: true,
        status: createDocumentStatus<SalesQuotation>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
    }),
    createCustomActionsColumn<SalesQuotation>((item, meta) => (
        <SalesQuotationRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
