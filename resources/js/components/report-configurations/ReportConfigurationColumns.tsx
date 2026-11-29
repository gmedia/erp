'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { LabelText } from '@/components/common/TranslatedText';
import { formatClassName } from '@/lib/status-badge';
import { type ReportConfiguration } from '@/types/report-configuration';
import {
    createActionsColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { type ColumnDef } from '@tanstack/react-table';

const reportTypeLabels: Record<string, { key: string; fallback: string }> = {
    balance_sheet: {
        key: 'page.report_configurations.view_report_type_balance_sheet',
        fallback: 'Balance Sheet',
    },
    income_statement: {
        key: 'page.report_configurations.view_report_type_income_statement',
        fallback: 'Income Statement',
    },
    cash_flow: {
        key: 'page.report_configurations.view_report_type_cash_flow',
        fallback: 'Cash Flow',
    },
    trial_balance: {
        key: 'page.report_configurations.view_report_type_trial_balance',
        fallback: 'Trial Balance',
    },
    custom: {
        key: 'page.report_configurations.view_report_type_custom',
        fallback: 'Custom',
    },
};

const renderReportTypeCell = ({
    row,
}: {
    row: { original: ReportConfiguration };
}) => {
    const value = row.original.report_type;
    const label = reportTypeLabels[value];

    return label ? <LabelText label={label} /> : formatClassName(value);
};

export const reportConfigurationColumns: ColumnDef<ReportConfiguration>[] = [
    createSelectColumn<ReportConfiguration>(),
    createTextColumn<ReportConfiguration>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        enableSorting: true,
        primary: true,
    }),
    createTextColumn<ReportConfiguration>({
        accessorKey: 'code',
        label: { key: 'column.code', fallback: 'Code' },
        enableSorting: true,
    }),
    {
        accessorKey: 'report_type',
        ...createSortingHeader({
            key: 'column.report_type',
            fallback: 'Report Type',
        }),
        cell: renderReportTypeCell,
    },
    {
        accessorKey: 'sections',
        header: () => (
            <LabelText
                label={{ key: 'column.sections', fallback: 'Sections' }}
            />
        ),
        cell: ({ row }) => {
            const sections = row.original.sections ?? [];
            return <span>{sections.length}</span>;
        },
    },
    {
        accessorKey: 'is_active',
        ...createSortingHeader({
            key: 'column.status',
            fallback: 'Status',
        }),
        cell: ({ row }) => (
            <StatusBadgeLabel
                status={row.getValue('is_active') ? 'active' : 'inactive'}
            />
        ),
    },
    {
        accessorKey: 'created_at',
        ...createSortingHeader({
            key: 'column.created_at',
            fallback: 'Created At',
        }),
        cell: ({ row }) =>
            formatDateByRegionalSettings(row.getValue('created_at') as string),
    },
    createActionsColumn<ReportConfiguration>(),
];
