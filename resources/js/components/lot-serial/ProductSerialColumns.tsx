'use client';

import {
    createActionsColumn,
    createDateColumn,
    createOptionalRelationColumn,
    createSelectColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import {
    createLotSerialStatusColumn,
    createLotSerialTitleColumn,
} from './lot-serial-columns';

export interface ProductSerial {
    id: number;
    ulid: string;
    serial_number: string;
    status: string;
    warranty_end_date: string | null;
    notes: string | null;
    product: { id: number; code: string; name: string } | null;
    warehouse: { id: number; code: string; name: string } | null;
    lot: {
        id: number;
        ulid: string;
        lot_number: string;
        expiry_date: string | null;
    } | null;
}

export type ProductSerialColumnActions = {
    canEdit: boolean;
    onEdit: (item: ProductSerial) => void;
    onTrace: (item: ProductSerial) => void;
};

export function createProductSerialColumns(
    actions: ProductSerialColumnActions,
): ColumnDef<ProductSerial>[] {
    return [
        createSelectColumn<ProductSerial>(),
        createLotSerialTitleColumn<ProductSerial>({
            id: 'serial_number',
            label: { key: 'column.serial_number', fallback: 'Serial Number' },
            title: (row) => row.serial_number,
        }),
        createOptionalRelationColumn<ProductSerial>({
            id: 'product',
            label: { key: 'column.product', fallback: 'Product' },
            mobile: 'subtitle',
            relation: (row) => row.product,
            wildcard: { key: 'filter.all_products', fallback: 'All products' },
        }),
        createOptionalRelationColumn<ProductSerial>({
            id: 'warehouse',
            label: { key: 'column.warehouse', fallback: 'Warehouse' },
            mobile: 'detail',
            relation: (row) => row.warehouse,
            wildcard: {
                key: 'filter.all_warehouses',
                fallback: 'All warehouses',
            },
        }),
        createOptionalRelationColumn<ProductSerial>({
            id: 'lot',
            label: { key: 'column.lot_number', fallback: 'Lot Number' },
            mobile: 'detail',
            relation: (row) =>
                row.lot ? { id: row.lot.id, name: row.lot.lot_number } : null,
            wildcard: {
                key: 'page.product_serials.no_lot',
                fallback: 'No lot',
            },
        }),
        createDateColumn<ProductSerial>({
            accessorKey: 'warranty_end_date',
            label: {
                key: 'column.warranty_end_date',
                fallback: 'Warranty Until',
            },
            mobile: 'detail',
        }),
        createLotSerialStatusColumn<ProductSerial>('serial'),
        createActionsColumn<ProductSerial>({
            onView: actions.onTrace,
            onEdit: actions.onEdit,
            canEdit: () => actions.canEdit,
        }),
    ];
}
