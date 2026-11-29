'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import { type BudgetVarianceItem } from '@/types/budget';
import { createSortingHeader, createTextColumn } from '@/utils/columns';
import { FORMAT_LOCALE, formatDate } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { type ColumnDef } from '@tanstack/react-table';

// Tone status mengikuti docs/ui-design-rules.md §2.5: sukses, warning,
// dan destructive-soft untuk kondisi negatif (bukan warna palet mentah).
function getVarianceStatusVariant(
    status: BudgetVarianceItem['status'],
): BadgeVariant {
    if (status === 'within_budget') return 'success';
    if (status === 'warning') return 'warning';
    return 'destructive-soft';
}

/**
 * Enum mentah dari API (`expense`, `revenue`, …) tidak boleh tampil apa adanya;
 * label diambil dari kamus `filter.account_type_*` dengan fallback Title Case.
 */
export function getAccountTypeLabel(accountType: string): TranslatableLabel {
    return {
        key: `filter.account_type_${accountType}`,
        fallback: formatStatusLabel(accountType),
    };
}

export function getVarianceStatusLabel(
    status: BudgetVarianceItem['status'],
): TranslatableLabel {
    return {
        key: `filter.${status}`,
        fallback: formatStatusLabel(status),
    };
}

function numericCell(value: string) {
    return <div className="text-right tabular-nums">{value}</div>;
}

export const budgetVarianceColumns: ColumnDef<BudgetVarianceItem>[] = [
    createTextColumn<BudgetVarianceItem>({
        accessorKey: 'account_code',
        label: { key: 'column.account_code', fallback: 'Account Code' },
        enableSorting: true,
    }),
    createTextColumn<BudgetVarianceItem>({
        accessorKey: 'account_name',
        label: { key: 'column.account_name', fallback: 'Account Name' },
        enableSorting: true,
    }),
    {
        accessorKey: 'account_type',
        enableSorting: false,
        cell: ({ row }) => {
            const accountType = String(row.getValue('account_type') ?? '');
            const label = getAccountTypeLabel(accountType);

            return (
                <div
                    className="max-w-56 truncate"
                    title={formatStatusLabel(accountType)}
                >
                    <LabelText label={label} />
                </div>
            );
        },
        ...createSortingHeader({
            key: 'column.type',
            fallback: 'Type',
        }),
    },
    {
        id: 'period',
        accessorFn: (row) => `${row.period_start}|${row.period_end}`,
        enableSorting: false,
        header: () => (
            <LabelText label={{ key: 'reports.period', fallback: 'Period' }} />
        ),
        cell: ({ row }) => {
            const start = formatDate(row.original.period_start);
            const end = formatDate(row.original.period_end);

            // Dua baris agar kolom Periode tetap sempit dan seluruh kolom
            // (termasuk Status) muat di 1440 px tanpa scroll horizontal.
            return (
                <div
                    className="flex flex-col leading-tight"
                    title={`${start} – ${end}`}
                >
                    <span>{start}</span>
                    <span className="text-xs text-muted-foreground">
                        – {end}
                    </span>
                </div>
            );
        },
    },
    {
        accessorKey: 'allocated',
        ...createSortingHeader(
            {
                key: 'column.allocated',
                fallback: 'Allocated',
            },
            { align: 'right' },
        ),
        cell: ({ row }) =>
            numericCell(
                formatCurrencyByRegionalSettings(
                    row.getValue('allocated') as number,
                    {
                        locale: FORMAT_LOCALE,
                    },
                ),
            ),
    },
    {
        accessorKey: 'actual',
        ...createSortingHeader(
            {
                key: 'column.actual',
                fallback: 'Actual',
            },
            { align: 'right' },
        ),
        cell: ({ row }) =>
            numericCell(
                formatCurrencyByRegionalSettings(
                    row.getValue('actual') as number,
                    {
                        locale: FORMAT_LOCALE,
                    },
                ),
            ),
    },
    {
        accessorKey: 'available',
        ...createSortingHeader(
            {
                key: 'column.available',
                fallback: 'Available',
            },
            { align: 'right' },
        ),
        cell: ({ row }) =>
            numericCell(
                formatCurrencyByRegionalSettings(
                    row.getValue('available') as number,
                    {
                        locale: FORMAT_LOCALE,
                    },
                ),
            ),
    },
    {
        accessorKey: 'variance_percent',
        ...createSortingHeader(
            {
                key: 'column.variance_percent',
                fallback: 'Variance %',
            },
            { align: 'right' },
        ),
        cell: ({ row }) => {
            const val = row.getValue('variance_percent') as number | null;
            return numericCell(
                val === null
                    ? '-'
                    : `${formatNumberByRegionalSettings(val, {
                          minimumFractionDigits: 2,
                          maximumFractionDigits: 2,
                      })}%`,
            );
        },
    },
    {
        accessorKey: 'status',
        ...createSortingHeader({
            key: 'column.status',
            fallback: 'Status',
        }),
        cell: ({ row }) => {
            const status = row.getValue(
                'status',
            ) as BudgetVarianceItem['status'];

            return (
                <Badge variant={getVarianceStatusVariant(status)}>
                    <LabelText label={getVarianceStatusLabel(status)} />
                </Badge>
            );
        },
    },
];
