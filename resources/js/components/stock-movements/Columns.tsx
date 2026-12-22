'use client';

import {
    SummaryCell,
    TextCell,
    WarehouseSummaryCell,
} from '@/components/common/ReportColumns';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import type { MobileColumnRole } from '@/types/table';
import {
    createCurrencyColumn,
    createNumberColumn,
    createSortingHeader,
} from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

export type StockMovementItem = {
    id: number;
    product: { id: number; code: string | null; name: string } | null;
    warehouse: {
        id: number;
        code: string | null;
        name: string;
        branch: { id: number; name: string } | null;
    } | null;
    movement_type: string;
    quantity_in: string;
    quantity_out: string;
    balance_after: string;
    unit_cost: string | null;
    average_cost_after: string | null;
    reference_number: string | null;
    moved_at: string | null;
    notes: string | null;
    created_by: { id: number; name: string; email: string } | null;
};

function createStockMovementNumberColumn(
    accessorKey:
        | 'quantity_in'
        | 'quantity_out'
        | 'balance_after'
        | 'unit_cost'
        | 'average_cost_after',
    label: TranslatableLabel,
    mobile?: MobileColumnRole,
): ColumnDef<StockMovementItem> {
    return createNumberColumn<StockMovementItem>({
        accessorKey,
        label,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
        mobile,
    });
}

function formatMovementType(value: string | null | undefined): string {
    if (!value) return '-';
    return value
        .split('_')
        .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
        .join(' ');
}

function formatDateTime(value: string | null | undefined): string {
    return formatDateTimeByRegionalSettings(value);
}

function getReferenceUrl(referenceNumber: string | null): string | undefined {
    if (!referenceNumber) return undefined;

    const ref = referenceNumber.toUpperCase();

    if (ref.startsWith('ST-')) {
        return `/stock-transfers?search=${encodeURIComponent(referenceNumber)}`;
    }

    if (ref.startsWith('SA-')) {
        return `/stock-adjustments?search=${encodeURIComponent(referenceNumber)}`;
    }

    if (ref.startsWith('SO-')) {
        return `/inventory-stocktakes?search=${encodeURIComponent(referenceNumber)}`;
    }

    if (ref.startsWith('SR-')) {
        return `/supplier-returns?search=${encodeURIComponent(referenceNumber)}`;
    }

    return undefined;
}

export function createStockMovementsColumns(): ColumnDef<StockMovementItem>[] {
    return [
        {
            id: 'moved_at',
            accessorFn: (row) => row.moved_at,
            ...createSortingHeader({
                key: 'column.moved_at',
                fallback: 'Moved At',
            }),
            meta: mobileCardMeta('detail', {
                key: 'column.moved_at',
                fallback: 'Moved At',
            }),
            cell: ({ row }) => (
                <TextCell value={formatDateTime(row.original.moved_at)} />
            ),
        },
        {
            id: 'product_name',
            header: () => (
                <LabelText
                    label={{ key: 'column.product', fallback: 'Product' }}
                />
            ),
            meta: mobileCardMeta('title', {
                key: 'column.product',
                fallback: 'Product',
            }),
            cell: ({ row }) => (
                <SummaryCell
                    primary={row.original.product?.name}
                    secondary={row.original.product?.code}
                />
            ),
        },
        {
            id: 'warehouse_name',
            header: () => (
                <LabelText
                    label={{ key: 'column.warehouse', fallback: 'Warehouse' }}
                />
            ),
            meta: mobileCardMeta('detail', {
                key: 'column.warehouse',
                fallback: 'Warehouse',
            }),
            cell: ({ row }) => (
                <WarehouseSummaryCell warehouse={row.original.warehouse} />
            ),
        },
        {
            accessorKey: 'movement_type',
            ...createSortingHeader({
                key: 'column.movement_type',
                fallback: 'Movement Type',
            }),
            meta: mobileCardMeta('badge', {
                key: 'column.movement_type',
                fallback: 'Movement Type',
            }),
            cell: ({ row }) => {
                const movementType = row.original.movement_type;

                if (!movementType) {
                    return <div>-</div>;
                }

                return (
                    <div>
                        <LabelText
                            label={{
                                key: `filter.movement_${movementType}`,
                                fallback: formatMovementType(movementType),
                            }}
                        />
                    </div>
                );
            },
        },
        {
            accessorKey: 'reference_number',
            ...createSortingHeader({
                key: 'column.reference',
                fallback: 'Reference',
            }),
            meta: mobileCardMeta('subtitle', {
                key: 'column.reference',
                fallback: 'Reference',
            }),
            cell: ({ row }) => {
                const ref = row.original.reference_number;
                const url = getReferenceUrl(ref);

                if (!ref) return <div>-</div>;

                if (!url) return <div>{ref}</div>;

                return (
                    <a href={url} className="text-info hover:underline">
                        {ref}
                    </a>
                );
            },
        },
        createStockMovementNumberColumn(
            'quantity_in',
            {
                key: 'column.qty_in',
                fallback: 'Qty In',
            },
            'detail',
        ),
        createStockMovementNumberColumn(
            'quantity_out',
            {
                key: 'column.qty_out',
                fallback: 'Qty Out',
            },
            'detail',
        ),
        createStockMovementNumberColumn(
            'balance_after',
            {
                key: 'column.balance',
                fallback: 'Balance',
            },
            'detail',
        ),
        createCurrencyColumn<StockMovementItem>({
            accessorKey: 'unit_cost',
            label: { key: 'column.unit_cost', fallback: 'Unit Cost' },
            maximumFractionDigits: 0,
            mobile: 'detail',
        }),
        createCurrencyColumn<StockMovementItem>({
            accessorKey: 'average_cost_after',
            label: { key: 'column.avg_cost', fallback: 'Avg Cost' },
            maximumFractionDigits: 0,
            mobile: 'hidden',
        }),
        {
            id: 'created_by',
            header: () => (
                <LabelText
                    label={{ key: 'column.created_by', fallback: 'Created By' }}
                />
            ),
            meta: mobileCardMeta('hidden', {
                key: 'column.created_by',
                fallback: 'Created By',
            }),
            cell: ({ row }) => (
                <TextCell value={row.original.created_by?.name} />
            ),
        },
    ];
}
