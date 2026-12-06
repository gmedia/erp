'use client';

import { LabelText } from '@/components/common/TranslatedText';
import {
    createActionsColumn,
    createDateColumn,
    createOptionalRelationColumn,
    createSelectColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import { LotSerialStatusBadge } from './LotSerialStatusBadge';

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
        {
            id: 'serial_number',
            accessorKey: 'serial_number',
            header: () => (
                <LabelText
                    label={{
                        key: 'column.serial_number',
                        fallback: 'Serial Number',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'column.serial_number',
                    fallback: 'Serial Number',
                },
                mobile: 'title',
                mobileLabel: {
                    key: 'column.serial_number',
                    fallback: 'Serial Number',
                },
            },
            cell: ({ row }) => (
                <div className="min-w-0">
                    <div className="truncate font-medium text-foreground">
                        {row.original.serial_number}
                    </div>
                    <div className="truncate text-xs text-muted-foreground">
                        {row.original.product?.code ?? ''}
                    </div>
                </div>
            ),
        },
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
            wildcard: { key: 'filter.all_lots', fallback: 'No lot' },
        }),
        createDateColumn<ProductSerial>({
            accessorKey: 'warranty_end_date',
            label: {
                key: 'column.warranty_end_date',
                fallback: 'Warranty Until',
            },
            mobile: 'detail',
        }),
        {
            id: 'status',
            accessorKey: 'status',
            header: () => (
                <LabelText
                    label={{ key: 'column.status', fallback: 'Status' }}
                />
            ),
            meta: {
                headerLabel: { key: 'column.status', fallback: 'Status' },
                mobileLabel: { key: 'column.status', fallback: 'Status' },
                mobile: 'detail',
            },
            enableSorting: false,
            cell: ({ row }) => (
                <LotSerialStatusBadge
                    kind="serial"
                    status={row.original.status}
                />
            ),
        },
        createActionsColumn<ProductSerial>({
            onView: actions.onTrace,
            onEdit: actions.onEdit,
            canEdit: () => actions.canEdit,
        }),
    ];
}
