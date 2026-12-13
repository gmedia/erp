'use client';

import { OfflineSyncBadge } from '@/components/common/OfflineSyncBadge';
import { GoodsReceiptRowActions } from '@/components/goods-receipts/GoodsReceiptRowActions';
import { buildOperationUrl } from '@/lib/offline/operations';
import { GoodsReceipt } from '@/types/goods-receipt';
import {
    type CustomTableMeta,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { ColumnDef } from '@tanstack/react-table';

const renderPoNumberCell = ({ row }: { row: { original: GoodsReceipt } }) => (
    <div>{row.original.purchase_order?.po_number ?? '-'}</div>
);

const renderWarehouseCell = ({ row }: { row: { original: GoodsReceipt } }) => (
    <div>{row.original.warehouse?.name ?? '-'}</div>
);

export const goodsReceiptColumns: ColumnDef<GoodsReceipt>[] = [
    createSelectColumn<GoodsReceipt>(),
    createTextColumn<GoodsReceipt>({
        accessorKey: 'gr_number',
        label: { key: 'column.gr_number', fallback: 'GR Number' },
        primary: true,
        mobile: 'title',
    }),
    {
        accessorKey: 'purchase_order',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.po_number', fallback: 'PO Number' },
        },
        ...createSortingHeader({
            key: 'column.po_number',
            fallback: 'PO Number',
        }),
        cell: renderPoNumberCell,
    },
    {
        accessorKey: 'warehouse',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.warehouse', fallback: 'Warehouse' },
        },
        ...createSortingHeader({
            key: 'column.warehouse',
            fallback: 'Warehouse',
        }),
        cell: renderWarehouseCell,
    },
    createDateColumn<GoodsReceipt>({
        accessorKey: 'receipt_date',
        label: { key: 'column.receipt_date', fallback: 'Receipt Date' },
        mobile: 'detail',
    }),
    createTextColumn<GoodsReceipt>({
        accessorKey: 'supplier_delivery_note',
        label: {
            key: 'column.supplier_delivery_note',
            fallback: 'Supplier Delivery Note',
        },
        mobile: 'hidden',
    }),
    createStatusBadgeColumn<GoodsReceipt>({
        accessorKey: 'status',
        label: { key: 'column.status', fallback: 'Status' },
        mobile: 'badge',
    }),
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<GoodsReceipt>
                | undefined;
            return (
                <div className="flex items-center gap-2">
                    <OfflineSyncBadge
                        url={buildOperationUrl(
                            'goodsReceipt.saveDraft',
                            row.original.ulid,
                        )}
                    />
                    <GoodsReceiptRowActions
                        item={row.original}
                        onView={meta?.onView}
                        onEdit={meta?.onEdit}
                        onDelete={meta?.onDelete}
                    />
                </div>
            );
        },
    },
];
