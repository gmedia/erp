'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { type CashFlowForecastAdjustment } from '@/types/cash-flow-forecast';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createCurrencyColumn,
    createDateColumn,
    createOptionalRelationColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import { forecastLabel } from './cashFlowForecastOptions';

type Row = CashFlowForecastAdjustment;

interface AdjustmentColumnActions {
    canEdit: (item: Row) => boolean;
    canDelete: (item: Row) => boolean;
    onEdit: (item: Row) => void;
    onDelete: (item: Row) => void;
}

/** Kolom enum bertipe teks yang diterjemahkan (`group.value`), mis. skenario & kategori. */
function createEnumColumn(
    accessorKey: 'scenario' | 'category',
    fallback: string,
): ColumnDef<Row> {
    const label = {
        key: `cash_flow_forecast.form.${accessorKey}`,
        fallback,
    };

    return {
        accessorKey,
        header: () => <LabelText label={label} />,
        meta: { headerLabel: label, mobileLabel: label, mobile: 'detail' },
        cell: ({ row }) => (
            <LabelText
                label={forecastLabel(accessorKey, row.original[accessorKey])}
            />
        ),
    };
}

function DirectionBadge({
    direction,
}: Readonly<{ direction: Row['direction'] }>) {
    return (
        <Badge variant={direction === 'inflow' ? 'success' : 'warning'}>
            <LabelText label={forecastLabel('direction', direction)} />
        </Badge>
    );
}

export function createAdjustmentColumns(
    actions: AdjustmentColumnActions,
): ColumnDef<Row>[] {
    const directionLabel = {
        key: 'cash_flow_forecast.form.direction',
        fallback: 'Direction',
    };

    return [
        createTextColumn<Row>({
            accessorKey: 'description',
            label: { key: 'column.description', fallback: 'Description' },
            primary: true,
            mobile: 'title',
        }),
        {
            id: 'direction',
            accessorKey: 'direction',
            header: () => <LabelText label={directionLabel} />,
            meta: {
                headerLabel: directionLabel,
                mobileLabel: directionLabel,
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <DirectionBadge direction={row.original.direction} />
            ),
        },
        createCurrencyColumn<Row>({
            accessorKey: 'amount',
            label: {
                key: 'cash_flow_forecast.form.amount',
                fallback: 'Amount (IDR)',
            },
            mobile: 'amount',
        }),
        createDateColumn<Row>({
            accessorKey: 'expected_date',
            label: {
                key: 'cash_flow_forecast.form.expected_date',
                fallback: 'Expected date',
            },
            mobile: 'detail',
        }),
        createEnumColumn('scenario', 'Scenario'),
        createEnumColumn('category', 'Category'),
        createOptionalRelationColumn<Row>({
            id: 'branch',
            label: { key: 'column.branch', fallback: 'Branch' },
            mobile: 'detail',
            relation: (row) => row.branch,
            wildcard: {
                key: 'cash_flow_forecast.form.branch_global',
                fallback: 'Global (all branches)',
            },
        }),
        createActiveStatusColumn<Row>(),
        createActionsColumn<Row>({
            onEdit: actions.onEdit,
            onDelete: actions.onDelete,
            canEdit: actions.canEdit,
            canDelete: actions.canDelete,
        }),
    ];
}
