'use client';

import { LabelText } from '@/components/common/TranslatedText';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createNumberColumn,
    createOptionalRelationColumn,
    createSelectColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export interface WarehouseReorderPoint {
    id: number;
    ulid: string;
    branch_id: number | null;
    warehouse_id: number;
    product_id: number;
    preferred_supplier_id: number | null;
    min_qty: string;
    max_qty: string | null;
    reorder_qty: string;
    lead_time_days: number;
    is_active: boolean;
    notes: string | null;
    branch: { id: number; name: string } | null;
    warehouse: { id: number; name: string; code: string } | null;
    product: { id: number; name: string; code: string } | null;
    preferred_supplier: { id: number; name: string } | null;
}

export type ReorderPointColumnActions = {
    canEdit: boolean;
    canDelete: boolean;
    onEdit: (item: WarehouseReorderPoint) => void;
    onDelete: (item: WarehouseReorderPoint) => void;
};

export function createReorderPointColumns(
    actions: ReorderPointColumnActions,
): ColumnDef<WarehouseReorderPoint>[] {
    return [
        createSelectColumn<WarehouseReorderPoint>(),
        {
            id: 'product',
            accessorFn: (row) => row.product?.name ?? '',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.reorder_points.product',
                        fallback: 'Product',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.reorder_points.product',
                    fallback: 'Product',
                },
                mobile: 'title',
                mobileLabel: {
                    key: 'page.reorder_points.product',
                    fallback: 'Product',
                },
            },
            enableSorting: false,
            cell: ({ row }) => (
                <div className="max-w-56 min-w-0">
                    <div className="truncate font-medium text-foreground">
                        {row.original.product?.name ?? '-'}
                    </div>
                    <div className="truncate text-xs text-muted-foreground">
                        {row.original.product?.code ?? ''}
                    </div>
                </div>
            ),
        },
        createOptionalRelationColumn<WarehouseReorderPoint>({
            id: 'warehouse',
            label: {
                key: 'page.reorder_points.warehouse',
                fallback: 'Warehouse',
            },
            mobile: 'subtitle',
            relation: (row) => row.warehouse,
            wildcard: {
                key: 'filter.all_warehouses',
                fallback: 'All warehouses',
            },
        }),
        createOptionalRelationColumn<WarehouseReorderPoint>({
            id: 'branch',
            label: { key: 'page.reorder_points.branch', fallback: 'Branch' },
            mobile: 'detail',
            relation: (row) => row.branch,
            wildcard: { key: 'filter.all_branches', fallback: 'All branches' },
        }),
        createNumberColumn<WarehouseReorderPoint>({
            accessorKey: 'min_qty',
            label: { key: 'page.reorder_points.min_qty', fallback: 'Min Qty' },
            mobile: 'detail',
            minimumFractionDigits: 0,
            maximumFractionDigits: 4,
        }),
        createNumberColumn<WarehouseReorderPoint>({
            accessorKey: 'max_qty',
            label: { key: 'page.reorder_points.max_qty', fallback: 'Max Qty' },
            mobile: 'detail',
            enableSorting: false,
            minimumFractionDigits: 0,
            maximumFractionDigits: 4,
        }),
        createNumberColumn<WarehouseReorderPoint>({
            accessorKey: 'reorder_qty',
            label: {
                key: 'page.reorder_points.reorder_qty',
                fallback: 'Reorder Qty',
            },
            mobile: 'detail',
            minimumFractionDigits: 0,
            maximumFractionDigits: 4,
        }),
        createNumberColumn<WarehouseReorderPoint>({
            accessorKey: 'lead_time_days',
            label: {
                key: 'page.reorder_points.lead_time',
                fallback: 'Lead Time (days)',
            },
            mobile: 'detail',
        }),
        createOptionalRelationColumn<WarehouseReorderPoint>({
            id: 'preferred_supplier',
            label: {
                key: 'page.reorder_points.preferred_supplier',
                fallback: 'Preferred Supplier',
            },
            mobile: 'detail',
            relation: (row) => row.preferred_supplier,
            wildcard: {
                key: 'page.reorder_points.no_supplier',
                fallback: 'No supplier',
            },
        }),
        createActiveStatusColumn<WarehouseReorderPoint>(),
        createActionsColumn<WarehouseReorderPoint>({
            onEdit: actions.onEdit,
            onDelete: actions.onDelete,
            canEdit: () => actions.canEdit,
            canDelete: () => actions.canDelete,
        }),
    ];
}
