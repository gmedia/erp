'use client';

import {
    createReportSummaryColumn,
    createReportTextColumn,
    createReportWarehouseColumn,
} from '@/components/common/ReportColumns';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { createNumberColumn } from '@/utils/columns';
import type { ColumnDef } from '@tanstack/react-table';

export type DemandForecastReportItem = {
    product: {
        id: number;
        code: string | null;
        name: string;
        category: { id: number | null; name: string | null };
    };
    warehouse: {
        id: number;
        code: string | null;
        name: string;
        branch: { id: number | null; name: string | null };
    };
    horizon_days: number;
    lookback_days: number;
    avg_daily_demand: string;
    seasonal_index: string;
    seasonal_applied: boolean;
    history_months: number;
    forecast_demand: string;
    on_hand_qty: string;
    reserved_qty: string;
    available_stock: string;
    current_stock: string;
    reorder_point: string;
    suggested_reorder_qty: string;
    needs_reorder: boolean;
    confidence: string;
};

const confidenceHeader = {
    key: 'demand_forecast.column.confidence',
    fallback: 'Confidence',
} as const;

function confidenceVariant(value: string): BadgeVariant {
    switch (value) {
        case 'high':
            return 'success';
        case 'medium':
            return 'info';
        case 'low':
            return 'warning';
        default:
            return 'neutral';
    }
}

function ConfidenceBadge({ value }: Readonly<{ value: string }>) {
    const { t } = useTranslation();
    const key = `demand_forecast.confidence.${value}`;
    const translated = t(key);
    const label = translated === key ? value.replaceAll('_', ' ') : translated;

    return <Badge variant={confidenceVariant(value)}>{label}</Badge>;
}

export const demandForecastReportColumns: ColumnDef<DemandForecastReportItem>[] =
    [
        createReportSummaryColumn<DemandForecastReportItem>({
            id: 'product_name',
            accessorKey: 'product.name',
            header: {
                key: 'demand_forecast.column.product',
                fallback: 'Product',
            },
            getPrimary: (item) => item.product?.name,
            getSecondary: (item) => item.product?.code,
            sortable: true,
            mobile: 'title',
        }),
        createReportTextColumn<DemandForecastReportItem>({
            id: 'category_name',
            accessorKey: 'product.category.name',
            header: {
                key: 'demand_forecast.column.category',
                fallback: 'Category',
            },
            getValue: (item) => item.product?.category?.name,
            sortable: true,
            mobile: 'subtitle',
        }),
        createReportWarehouseColumn<DemandForecastReportItem>({
            id: 'warehouse_name',
            accessorKey: 'warehouse.name',
            header: {
                key: 'demand_forecast.column.warehouse',
                fallback: 'Warehouse',
            },
            getWarehouse: (item) => item.warehouse,
            sortable: true,
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'available_stock',
            label: {
                key: 'demand_forecast.column.available_stock',
                fallback: 'Available Stock',
            },
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
            mobile: 'detail',
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'reorder_point',
            label: {
                key: 'demand_forecast.column.reorder_point',
                fallback: 'Reorder Point',
            },
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
            mobile: 'detail',
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'avg_daily_demand',
            label: {
                key: 'demand_forecast.column.avg_daily_demand',
                fallback: 'Avg Daily Demand',
            },
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
            mobile: 'detail',
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'seasonal_index',
            label: {
                key: 'demand_forecast.column.seasonal_index',
                fallback: 'Seasonal Index',
            },
            minimumFractionDigits: 2,
            maximumFractionDigits: 4,
            mobile: 'detail',
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'forecast_demand',
            label: {
                key: 'demand_forecast.column.forecast_demand',
                fallback: 'Forecast Demand',
            },
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
            mobile: 'amount',
        }),
        createNumberColumn<DemandForecastReportItem>({
            accessorKey: 'suggested_reorder_qty',
            label: {
                key: 'demand_forecast.column.suggested_reorder_qty',
                fallback: 'Suggested Reorder Qty',
            },
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
            mobile: 'amount',
        }),
        {
            id: 'confidence',
            accessorKey: 'confidence',
            header: () => <LabelText label={confidenceHeader} />,
            enableSorting: false,
            meta: {
                headerLabel: confidenceHeader,
                mobile: 'badge',
                mobileLabel: confidenceHeader,
            },
            cell: ({ row }) => (
                <ConfidenceBadge value={row.original.confidence} />
            ),
        },
    ];
