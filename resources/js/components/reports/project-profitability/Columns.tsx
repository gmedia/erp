import { createReportTextColumn } from '@/components/common/ReportColumns';
import { LabelText } from '@/components/common/TranslatedText';
import { ProjectStatusBadge } from '@/components/projects/ProjectBadges';
import { formatProjectAmount } from '@/components/projects/ProjectMoney';
import { createSortingHeader } from '@/utils/columns';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import type { ProjectProfitabilityRow } from './types';

const STATUS_HEADER = { key: 'column.status', fallback: 'Status' };

function percent(value: string | null): string {
    if (value === null) {
        return '-';
    }

    return `${formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}%`;
}

type MoneyKey = Exclude<
    {
        [K in keyof ProjectProfitabilityRow]: ProjectProfitabilityRow[K] extends string
            ? K
            : never;
    }[keyof ProjectProfitabilityRow],
    'ulid' | 'project_number' | 'name' | 'status' | 'billing_type'
>;

function moneyColumn(
    key: MoneyKey,
    labelKey: string,
    fallback: string,
    sortable = true,
): ColumnDef<ProjectProfitabilityRow> {
    return createReportTextColumn<ProjectProfitabilityRow>({
        accessorKey: key,
        header: { key: labelKey, fallback },
        getValue: (row) => formatProjectAmount(row[key]),
        align: 'right',
        sortable,
    });
}

export const projectProfitabilityColumns: ColumnDef<ProjectProfitabilityRow>[] =
    [
        {
            accessorKey: 'project_number',
            meta: {
                headerLabel: {
                    key: 'page.project_profitability.column.project',
                    fallback: 'Project',
                },
            },
            ...createSortingHeader({
                key: 'page.project_profitability.column.project',
                fallback: 'Project',
            }),
            cell: ({ row }) => (
                <div className="min-w-0">
                    <Link
                        to={`/projects/${row.original.ulid}`}
                        className="font-medium text-primary underline underline-offset-2"
                        data-testid="project-profitability-link"
                    >
                        {row.original.project_number}
                    </Link>
                    <div className="max-w-[16rem] truncate text-xs text-muted-foreground">
                        {row.original.name}
                    </div>
                </div>
            ),
        },
        createReportTextColumn<ProjectProfitabilityRow>({
            id: 'customer',
            header: { key: 'column.customer', fallback: 'Customer' },
            getValue: (row) => row.customer?.name ?? '-',
        }),
        {
            accessorKey: 'status',
            meta: {
                headerLabel: { key: 'column.status', fallback: 'Status' },
            },
            enableSorting: false,
            header: () => <LabelText label={STATUS_HEADER} />,
            cell: ({ row }) => (
                <ProjectStatusBadge status={row.original.status} />
            ),
        },
        moneyColumn(
            'contract_value',
            'page.project_profitability.column.contract_value',
            'Contract Value',
        ),
        moneyColumn(
            'budget_amount',
            'page.project_profitability.column.budget',
            'Budget',
        ),
        moneyColumn(
            'actual_labor_cost',
            'page.project_profitability.column.actual_labor',
            'Actual Labor',
        ),
        moneyColumn(
            'actual_expense_cost',
            'page.project_profitability.column.actual_direct',
            'Actual Direct Cost',
        ),
        moneyColumn(
            'total_actual_cost',
            'page.project_profitability.column.actual_total',
            'Total Actual Cost',
        ),
        moneyColumn(
            'budget_variance',
            'page.project_profitability.column.variance',
            'Budget Variance',
        ),
        createReportTextColumn<ProjectProfitabilityRow>({
            accessorKey: 'budget_utilization_percent',
            header: {
                key: 'page.project_profitability.column.utilization',
                fallback: 'Budget Used',
            },
            getValue: (row) => percent(row.budget_utilization_percent),
            align: 'right',
        }),
        moneyColumn(
            'recognized_revenue',
            'page.project_profitability.column.revenue',
            'Recognized Revenue',
        ),
        moneyColumn(
            'gross_margin',
            'page.project_profitability.column.margin',
            'Gross Margin',
        ),
        createReportTextColumn<ProjectProfitabilityRow>({
            accessorKey: 'gross_margin_percent',
            header: {
                key: 'page.project_profitability.column.margin_percent',
                fallback: 'Margin %',
            },
            getValue: (row) => percent(row.gross_margin_percent),
            align: 'right',
        }),
    ];

export { percent as formatProfitabilityPercent };
