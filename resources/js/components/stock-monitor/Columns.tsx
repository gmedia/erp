'use client';

import {
    createReportSummaryColumn,
    createReportTextColumn,
    createReportWarehouseColumn,
} from '@/components/common/ReportColumns';
import { createCurrencyColumn, createNumberColumn } from '@/utils/columns';
import { formatDateTimeOrDateByRegionalSettings } from '@/utils/date-format';
import { withMobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

export type StockMonitorItem = {
    id: number;
    product: {
        id: number;
        code: string | null;
        name: string;
        category: { id: number; name: string } | null;
    } | null;
    warehouse: {
        id: number;
        code: string | null;
        name: string;
        branch: { id: number; name: string } | null;
    } | null;
    quantity_on_hand: string;
    average_cost: string;
    stock_value: string;
    moved_at: string | null;
};

function formatDate(value: string | null | undefined): string {
    return formatDateTimeOrDateByRegionalSettings(value);
}

export function createStockMonitorColumns(): ColumnDef<StockMonitorItem>[] {
    return [
        withMobileCardMeta(
            createReportSummaryColumn<StockMonitorItem>({
                id: 'product_name',
                header: { key: 'column.product', fallback: 'Product' },
                getPrimary: (item) => item.product?.name,
                getSecondary: (item) => item.product?.code,
                className: 'max-w-44',
            }),
            'title',
            { key: 'column.product', fallback: 'Product' },
        ),
        withMobileCardMeta(
            createReportTextColumn<StockMonitorItem>({
                id: 'category_name',
                header: { key: 'column.category', fallback: 'Category' },
                getValue: (item) => item.product?.category?.name,
                className: 'max-w-40',
            }),
            'subtitle',
            { key: 'column.category', fallback: 'Category' },
        ),
        withMobileCardMeta(
            createReportWarehouseColumn<StockMonitorItem>({
                id: 'warehouse_name',
                header: { key: 'column.warehouse', fallback: 'Warehouse' },
                getWarehouse: (item) => item.warehouse,
                className: 'max-w-48',
            }),
            'detail',
            { key: 'column.warehouse', fallback: 'Warehouse' },
        ),
        withMobileCardMeta(
            createNumberColumn<StockMonitorItem>({
                accessorKey: 'quantity_on_hand',
                label: {
                    key: 'column.qty_on_hand',
                    fallback: 'Qty On Hand',
                },
                minimumFractionDigits: 0,
                maximumFractionDigits: 2,
            }),
            'detail',
            { key: 'column.qty_on_hand', fallback: 'Qty On Hand' },
        ),
        withMobileCardMeta(
            createCurrencyColumn<StockMonitorItem>({
                accessorKey: 'average_cost',
                label: { key: 'column.avg_cost', fallback: 'Avg Cost' },
            }),
            'hidden',
            { key: 'column.avg_cost', fallback: 'Avg Cost' },
        ),
        withMobileCardMeta(
            createCurrencyColumn<StockMonitorItem>({
                accessorKey: 'stock_value',
                label: { key: 'column.stock_value', fallback: 'Stock Value' },
            }),
            'amount',
            { key: 'column.stock_value', fallback: 'Stock Value' },
        ),
        withMobileCardMeta(
            createReportTextColumn<StockMonitorItem>({
                accessorKey: 'moved_at',
                header: {
                    key: 'column.last_movement',
                    fallback: 'Last Movement',
                },
                getValue: (item) => formatDate(item.moved_at),
                sortable: true,
                className: 'max-w-28 whitespace-nowrap',
            }),
            'detail',
            { key: 'column.last_movement', fallback: 'Last Movement' },
        ),
    ];
}
