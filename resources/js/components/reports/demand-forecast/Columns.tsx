'use client';

import {
    createReportSummaryColumn,
    createReportTextColumn,
    createReportWarehouseColumn,
} from '@/components/common/ReportColumns';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { useTranslation } from '@/contexts/i18n-context';
import type { MobileColumnRole } from '@/types/table';
import { createNumberColumn } from '@/utils/columns';
import type {
    CellContext,
    ColumnDef,
    HeaderContext,
} from '@tanstack/react-table';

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

type NumericAccessorKey =
    | 'available_stock'
    | 'reorder_point'
    | 'avg_daily_demand'
    | 'seasonal_index'
    | 'forecast_demand'
    | 'suggested_reorder_qty';

function numberColumn(
    accessorKey: NumericAccessorKey,
    fallback: string,
    mobile: MobileColumnRole = 'detail',
    minimumFractionDigits = 0,
    maximumFractionDigits = 2,
): ColumnDef<DemandForecastReportItem> {
    return createNumberColumn<DemandForecastReportItem>({
        accessorKey,
        label: {
            key: `demand_forecast.column.${accessorKey}`,
            fallback,
        },
        minimumFractionDigits,
        maximumFractionDigits,
        mobile,
    });
}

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

function ReplenishmentSelectAllHeader({
    table,
}: HeaderContext<DemandForecastReportItem, unknown>) {
    const { t } = useTranslation();
    const allSelected = table.getIsAllPageRowsSelected();
    const someSelected = table.getIsSomePageRowsSelected();
    const anySelectable = table
        .getRowModel()
        .rows.some((row) => row.getCanSelect());
    let checked: boolean | 'indeterminate' = false;

    if (allSelected) {
        checked = true;
    } else if (someSelected) {
        checked = 'indeterminate';
    }

    return (
        <Checkbox
            checked={checked}
            disabled={!anySelectable}
            onCheckedChange={(value) =>
                table.toggleAllPageRowsSelected(!!value)
            }
            aria-label={t('demand_forecast.replenishment.select_all')}
            data-testid="select-all"
        />
    );
}

function ReplenishmentSelectRowCell({
    row,
}: CellContext<DemandForecastReportItem, unknown>) {
    const { t } = useTranslation();
    const selectable = row.getCanSelect();

    return (
        <Checkbox
            checked={row.getIsSelected()}
            disabled={!selectable}
            onCheckedChange={(value) => row.toggleSelected(!!value)}
            aria-label={
                selectable
                    ? t('demand_forecast.replenishment.select_row')
                    : t('demand_forecast.replenishment.not_selectable')
            }
            data-testid="select-row"
        />
    );
}

function createReplenishmentSelectColumn(): ColumnDef<DemandForecastReportItem> {
    return {
        id: 'select',
        header: (context) => <ReplenishmentSelectAllHeader {...context} />,
        cell: (context) => <ReplenishmentSelectRowCell {...context} />,
        enableSorting: false,
        enableHiding: false,
    };
}

export function createDemandForecastReportColumns(
    options: { withSelection?: boolean } = {},
): ColumnDef<DemandForecastReportItem>[] {
    const columns: ColumnDef<DemandForecastReportItem>[] = [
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
        numberColumn('available_stock', 'Available Stock'),
        numberColumn('reorder_point', 'Reorder Point'),
        numberColumn('avg_daily_demand', 'Avg Daily Demand'),
        numberColumn('seasonal_index', 'Seasonal Index', 'detail', 2, 4),
        numberColumn('forecast_demand', 'Forecast Demand', 'amount'),
        numberColumn(
            'suggested_reorder_qty',
            'Suggested Reorder Qty',
            'amount',
        ),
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

    return options.withSelection
        ? [createReplenishmentSelectColumn(), ...columns]
        : columns;
}

export const demandForecastReportColumns = createDemandForecastReportColumns();
