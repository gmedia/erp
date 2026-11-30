'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { PurchaseOrder } from '@/types/purchase-order';
import {
    createActionsColumn,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

const renderSupplierCell = ({ row }: { row: { original: PurchaseOrder } }) => (
    <div>{row.original.supplier?.name ?? '-'}</div>
);

const renderWarehouseCell = ({ row }: { row: { original: PurchaseOrder } }) => (
    <div>{row.original.warehouse?.name ?? '-'}</div>
);

const renderStatusCell = ({ row }: { row: { original: PurchaseOrder } }) => (
    <StatusBadgeLabel status={row.original.status} />
);

export const purchaseOrderColumns: ColumnDef<PurchaseOrder>[] = [
    createSelectColumn<PurchaseOrder>(),
    createTextColumn<PurchaseOrder>({
        accessorKey: 'po_number',
        label: { key: 'column.po_number', fallback: 'PO Number' },
        primary: true,
        description: (row) => row.warehouse?.name ?? null,
        mobile: 'title',
    }),
    {
        accessorKey: 'supplier',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.supplier', fallback: 'Supplier' },
        },
        ...createSortingHeader({
            key: 'column.supplier',
            fallback: 'Supplier',
        }),
        cell: renderSupplierCell,
    },
    {
        accessorKey: 'warehouse',
        meta: {
            mobile: 'hidden',
            mobileLabel: { key: 'column.warehouse', fallback: 'Warehouse' },
        },
        ...createSortingHeader({
            key: 'column.warehouse',
            fallback: 'Warehouse',
        }),
        cell: renderWarehouseCell,
    },
    createDateColumn<PurchaseOrder>({
        accessorKey: 'order_date',
        label: { key: 'column.order_date', fallback: 'Order Date' },
        mobile: 'detail',
    }),
    createDateColumn<PurchaseOrder>({
        accessorKey: 'expected_delivery_date',
        label: {
            key: 'column.expected_delivery',
            fallback: 'Expected Delivery',
        },
        mobile: 'detail',
    }),
    createTextColumn<PurchaseOrder>({
        accessorKey: 'currency',
        label: { key: 'column.currency', fallback: 'Currency' },
        mobile: 'detail',
    }),
    {
        accessorKey: 'status',
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: renderStatusCell,
    },
    {
        accessorKey: 'grand_total',
        meta: {
            numeric: true,
            mobile: 'amount',
            mobileLabel: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
        ...createSortingHeader(
            {
                key: 'column.grand_total',
                fallback: 'Grand Total',
            },
            { align: 'right' },
        ),
        cell: ({ row }) => (
            <div className="text-right">
                {formatCurrencyByRegionalSettings(row.original.grand_total, {
                    locale: FORMAT_LOCALE,
                    currency: row.original.currency || undefined,
                })}
            </div>
        ),
    },
    createActionsColumn<PurchaseOrder>(),
];
