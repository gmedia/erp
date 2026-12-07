'use client';

import { LabelText } from '@/components/common/TranslatedText';
import {
    createActionsColumn,
    createDateColumn,
    createNumberColumn,
    createOptionalRelationColumn,
    createSelectColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import {
    createLotSerialStatusColumn,
    createLotSerialTitleColumn,
} from './lot-serial-columns';
import { daysUntilExpiry } from './lot-serial-helpers';

export interface ProductLot {
    id: number;
    ulid: string;
    lot_number: string;
    manufacture_date: string | null;
    expiry_date: string | null;
    qty_on_hand: string;
    qty_reserved: string;
    available_quantity: string;
    unit_cost: string;
    status: string;
    notes: string | null;
    serials_count?: number;
    branch: { id: number; name: string } | null;
    product: {
        id: number;
        code: string;
        name: string;
        tracking_mode: string;
    } | null;
    warehouse: { id: number; code: string; name: string } | null;
}

export type ProductLotColumnActions = {
    canEdit: boolean;
    onEdit: (item: ProductLot) => void;
    onTrace: (item: ProductLot) => void;
};

export function createProductLotColumns(
    actions: ProductLotColumnActions,
): ColumnDef<ProductLot>[] {
    return [
        createSelectColumn<ProductLot>(),
        createLotSerialTitleColumn<ProductLot>({
            id: 'lot_number',
            label: { key: 'column.lot_number', fallback: 'Lot Number' },
            title: (row) => row.lot_number,
        }),
        createOptionalRelationColumn<ProductLot>({
            id: 'product',
            label: { key: 'column.product', fallback: 'Product' },
            mobile: 'subtitle',
            relation: (row) => row.product,
            wildcard: { key: 'filter.all_products', fallback: 'All products' },
        }),
        createOptionalRelationColumn<ProductLot>({
            id: 'warehouse',
            label: { key: 'column.warehouse', fallback: 'Warehouse' },
            mobile: 'detail',
            relation: (row) => row.warehouse,
            wildcard: {
                key: 'filter.all_warehouses',
                fallback: 'All warehouses',
            },
        }),
        createDateColumn<ProductLot>({
            accessorKey: 'expiry_date',
            label: { key: 'column.expiry_date', fallback: 'Expiry Date' },
            mobile: 'detail',
        }),
        createNumberColumn<ProductLot>({
            accessorKey: 'available_quantity',
            label: { key: 'column.available_quantity', fallback: 'Available' },
            mobile: 'detail',
            minimumFractionDigits: 0,
            maximumFractionDigits: 4,
        }),
        createLotSerialStatusColumn<ProductLot>('lot'),
        {
            id: 'days_left',
            accessorFn: (row) =>
                daysUntilExpiry(row.expiry_date) ?? Number.MAX_SAFE_INTEGER,
            header: () => (
                <LabelText
                    label={{ key: 'column.days_left', fallback: 'Days Left' }}
                />
            ),
            meta: {
                headerLabel: { key: 'column.days_left', fallback: 'Days Left' },
                mobileLabel: { key: 'column.days_left', fallback: 'Days Left' },
                mobile: 'detail',
            },
            enableSorting: false,
            cell: ({ row }) => {
                const days = daysUntilExpiry(row.original.expiry_date);
                return <span className="tabular-nums">{days ?? '-'}</span>;
            },
        },
        createActionsColumn<ProductLot>({
            onView: actions.onTrace,
            onEdit: actions.onEdit,
            canEdit: () => actions.canEdit,
        }),
    ];
}
