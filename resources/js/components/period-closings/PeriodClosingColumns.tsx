'use client';

import { PeriodClosingRowActions } from '@/components/period-closings/PeriodClosingRowActions';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatStatusLabel, statusBadgeVariant } from '@/lib/status-badge';
import { type PeriodClosing } from '@/types/period-closing';
import {
    type CustomTableMeta,
    createSelectColumn,
    createSortingHeader,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { type ColumnDef } from '@tanstack/react-table';

function formatMonthName(value: unknown): string {
    const month = Number(value);
    if (!Number.isInteger(month) || month < 1 || month > 12) {
        return '-';
    }

    return formatDateByRegionalSettings(new Date(2000, month - 1, 1), {
        dateFormat: 'F',
        locale: 'en-US',
    });
}

function ClosingTypeCell({ type }: { type: PeriodClosing['closing_type'] }) {
    const { t } = useTranslation();
    return type === 'monthly'
        ? t('periodClosings.typeMonthly')
        : t('periodClosings.typeAnnual');
}

export const periodClosingColumns: ColumnDef<PeriodClosing>[] = [
    createSelectColumn<PeriodClosing>(),
    {
        accessorKey: 'fiscal_year_id',
        meta: {
            mobile: 'title',
            mobileLabel: { key: 'column.fiscal_year', fallback: 'Fiscal Year' },
        },
        ...createSortingHeader({
            key: 'column.fiscal_year',
            fallback: 'Fiscal Year',
        }),
        cell: ({ row }) => row.original.fiscal_year?.name || '-',
    },
    {
        accessorKey: 'period_month',
        meta: {
            mobile: 'subtitle',
            mobileLabel: {
                key: 'column.period_month',
                fallback: 'Period Month',
            },
        },
        ...createSortingHeader({
            key: 'column.period_month',
            fallback: 'Period Month',
        }),
        cell: ({ row }) => (
            <span>{formatMonthName(row.getValue('period_month'))}</span>
        ),
    },
    {
        accessorKey: 'period_year',
        meta: {
            mobile: 'hidden',
            mobileLabel: { key: 'column.period_year', fallback: 'Period Year' },
        },
        ...createSortingHeader({
            key: 'column.period_year',
            fallback: 'Period Year',
        }),
    },
    {
        accessorKey: 'closing_type',
        meta: {
            mobile: 'detail',
            mobileLabel: {
                key: 'column.closing_type',
                fallback: 'Closing Type',
            },
        },
        ...createSortingHeader({
            key: 'column.closing_type',
            fallback: 'Closing Type',
        }),
        cell: ({ row }) => (
            <ClosingTypeCell type={row.getValue('closing_type')} />
        ),
    },
    {
        accessorKey: 'status',
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: ({ row }) => {
            const status = row.getValue('status') as string;
            return (
                <Badge variant={statusBadgeVariant(status)}>
                    {formatStatusLabel(status)}
                </Badge>
            );
        },
    },
    {
        accessorKey: 'net_income',
        meta: {
            numeric: true,
            mobile: 'amount',
            mobileLabel: { key: 'column.net_income', fallback: 'Net Income' },
        },
        ...createSortingHeader(
            { key: 'column.net_income', fallback: 'Net Income' },
            { align: 'right' },
        ),
        cell: ({ row }) => {
            const { status, net_income: netIncome } = row.original;
            const currency = (row.original as { currency?: string | null })
                .currency;

            if (status === 'draft') {
                return <div className="text-right">-</div>;
            }

            return (
                <div
                    className={`text-right ${Number(netIncome) < 0 ? 'text-destructive' : ''}`}
                >
                    {formatCurrencyByRegionalSettings(netIncome, {
                        locale: FORMAT_LOCALE,
                        currency: currency || undefined,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </div>
            );
        },
    },
    {
        accessorKey: 'closed_at',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.closed_at', fallback: 'Closed At' },
        },
        ...createSortingHeader({
            key: 'column.closed_at',
            fallback: 'Closed At',
        }),
        cell: ({ row }) => {
            const date = row.getValue('closed_at') as string | null;
            return date ? formatDateByRegionalSettings(date) : '-';
        },
    },
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<PeriodClosing>
                | undefined;
            return (
                <PeriodClosingRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
