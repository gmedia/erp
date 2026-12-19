'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { mobileCardMeta, withMobileCardMeta } from '@/utils/mobile-card-meta';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { ProductionOrderStatusBadge } from './ProductionOrderStatusBadge';
import { isEditableOrder } from './production-order-helpers';

export interface ProductionOrderPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
}

export type ProductionOrderColumnActions = ProductionOrderPermissions & {
    onView: (order: ProductionOrderItem) => void;
    onEdit: (order: ProductionOrderItem) => void;
    onDelete: (order: ProductionOrderItem) => void;
};

const label = (key: string, fallback: string) => ({ key, fallback });

export function createProductionOrderColumns(
    actions: ProductionOrderColumnActions,
): ColumnDef<ProductionOrderItem>[] {
    const canEditRow = (order: ProductionOrderItem) =>
        actions.canEdit && isEditableOrder(order);
    const canDeleteRow = (order: ProductionOrderItem) =>
        actions.canDelete && isEditableOrder(order);

    return [
        createTextColumn<ProductionOrderItem>({
            accessorKey: 'order_number',
            label: label('page.production_orders.column.order_number', 'Order'),
            mobile: 'title',
            primary: true,
        }),
        withMobileCardMeta(
            {
                id: 'product',
                accessorFn: (row) => row.product?.name ?? '',
                header: () => (
                    <LabelText
                        label={label(
                            'page.production_orders.column.product',
                            'Finished Product',
                        )}
                    />
                ),
                cell: ({ row }) => (
                    <div className="max-w-56 min-w-0">
                        <div className="truncate font-medium">
                            {row.original.product.name}
                        </div>
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.product.code}
                        </div>
                    </div>
                ),
            },
            'subtitle',
            label('page.production_orders.column.product', 'Finished Product'),
        ),
        withMobileCardMeta(
            {
                id: 'quantity',
                accessorFn: (row) => Number(row.quantity),
                meta: { numeric: true, align: 'right' },
                header: () => (
                    <div className="text-right">
                        <LabelText
                            label={label(
                                'page.production_orders.column.quantity',
                                'Quantity',
                            )}
                        />
                    </div>
                ),
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {formatNumberByRegionalSettings(row.original.quantity)}
                        {row.original.unit?.name
                            ? ` ${row.original.unit.name}`
                            : ''}
                    </div>
                ),
            },
            'detail',
            label('page.production_orders.column.quantity', 'Quantity'),
        ),
        withMobileCardMeta(
            {
                id: 'branch',
                accessorFn: (row) => row.branch?.name ?? '',
                header: () => (
                    <LabelText
                        label={label(
                            'page.production_orders.column.branch',
                            'Branch',
                        )}
                    />
                ),
                cell: ({ row }) => row.original.branch?.name ?? '-',
            },
            'detail',
            label('page.production_orders.column.branch', 'Branch'),
        ),
        createDateColumn<ProductionOrderItem>({
            accessorKey: 'planned_start_date',
            label: label(
                'page.production_orders.column.planned_start',
                'Planned Start',
            ),
            mobile: 'detail',
        }),
        {
            id: 'status',
            accessorFn: (row) => row.status,
            header: () => (
                <LabelText
                    label={label(
                        'page.production_orders.column.status',
                        'Status',
                    )}
                />
            ),
            meta: mobileCardMeta(
                'badge',
                label('page.production_orders.column.status', 'Status'),
            ),
            cell: ({ row }) => (
                <ProductionOrderStatusBadge status={row.original.status} />
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            // Kartu ponsel memakai meta ini; eksekusi (rilis, material, selesai, balik) ada di dialog Lihat.
            meta: {
                onView: actions.onView,
                onEdit: actions.canEdit ? actions.onEdit : undefined,
                canEdit: canEditRow,
                onDelete: actions.canDelete ? actions.onDelete : undefined,
                canDelete: canDeleteRow,
            },
            cell: ({ row }) => (
                // Sel sticky Actions memakai hover `bg-muted` solid, sedangkan baris
                // memakai `bg-muted/50`; lapisan tonal dalam menyamakan warna hover.
                <div className="-mx-2 -my-1.5 bg-background">
                    <div className="flex items-center px-2 py-1.5 group-hover:bg-muted/50 group-data-[state=selected]:bg-muted">
                        <GenericActions
                            item={row.original}
                            onView={actions.onView}
                            onEdit={
                                canEditRow(row.original)
                                    ? actions.onEdit
                                    : undefined
                            }
                            onDelete={
                                canDeleteRow(row.original)
                                    ? actions.onDelete
                                    : undefined
                            }
                        />
                    </div>
                </div>
            ),
        },
    ];
}
