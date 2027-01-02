'use client';

import {
    labelFallbackText,
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import {
    formatStatusLabel,
    statusBadgeVariant,
    statusTranslationKey,
} from '@/lib/status-badge';
import { cn } from '@/lib/utils';
import type { MobileColumnLabel, MobileColumnRole } from '@/types/table';
import { createSortingHeader } from '@/utils/columns';
import type { CellContext, ColumnDef } from '@tanstack/react-table';
import type { ComponentProps, ReactNode } from 'react';

type DisplayValue = ReactNode | null;

type WarehouseSummary = {
    name: string | null;
    code?: string | null;
    branch?: { name: string | null } | null;
} | null;

type SummaryColumnOptions<TData> = {
    id?: string;
    accessorKey?: string;
    header: TranslatableLabel;
    getPrimary: (row: TData) => DisplayValue;
    getSecondary: (row: TData) => DisplayValue;
    sortable?: boolean;
    className?: string;
    mobile?: MobileColumnRole;
    mobileLabel?: MobileColumnLabel;
};

type TextColumnOptions<TData> = {
    id?: string;
    accessorKey?: string;
    header: TranslatableLabel;
    getValue: (row: TData) => DisplayValue;
    className?: string;
    sortable?: boolean;
    align?: 'left' | 'right';
    mobile?: MobileColumnRole;
    mobileLabel?: MobileColumnLabel;
};

type WarehouseColumnOptions<TData> = {
    id?: string;
    accessorKey?: string;
    header: TranslatableLabel;
    getWarehouse: (row: TData) => WarehouseSummary;
    sortable?: boolean;
    className?: string;
};

type StatusBadgeColumnOptions<TData> = {
    id?: string;
    accessorKey: string;
    header: TranslatableLabel;
    getValue: (row: TData) => string | null | undefined;
    getVariant?: (
        row: TData,
    ) => ComponentProps<typeof Badge>['variant'] | undefined;
    mobile?: MobileColumnRole;
    mobileLabel?: MobileColumnLabel;
};

type ReportDisplayColumnOptions<TData> = {
    id?: string;
    accessorKey?: string;
    header: TranslatableLabel;
    sortable?: boolean;
    align?: 'left' | 'right';
    renderCell: (row: TData) => ReactNode;
    mobile?: MobileColumnRole;
    mobileLabel?: MobileColumnLabel;
};

function resolveDisplayValue(value: DisplayValue): ReactNode {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

export function formatReportLabel(value: string | null | undefined): string {
    if (!value) return '-';
    return value.replaceAll('_', ' ');
}

export function formatWarehouseCodeLabel(
    code: string | null | undefined,
    branchName: string | null | undefined,
): string {
    return (code ?? '-') + (branchName ? ` • ${branchName}` : '');
}

export function SummaryCell({
    primary,
    secondary,
    className,
}: Readonly<{
    primary: DisplayValue;
    secondary: DisplayValue;
    className?: string;
}>) {
    return (
        <div className={cn('max-w-[16rem] space-y-0.5', className)}>
            <TruncatedText className="font-medium" value={primary} />
            <TruncatedText
                className="text-xs text-muted-foreground"
                value={secondary}
            />
        </div>
    );
}

const NUMERIC_CELL_CLASS =
    'min-w-[6.5rem] whitespace-nowrap text-right tabular-nums';

function TruncatedText({
    value,
    className,
}: Readonly<{
    value: DisplayValue;
    className?: string;
}>) {
    const display = resolveDisplayValue(value);
    const title = typeof display === 'string' ? display : undefined;
    return (
        <div className={cn('truncate', className)} title={title}>
            {display}
        </div>
    );
}

export function TextCell({
    value,
    className,
    numeric = false,
}: Readonly<{
    value: DisplayValue;
    className?: string;
    numeric?: boolean;
}>) {
    if (numeric) {
        return (
            <div className={cn(NUMERIC_CELL_CLASS, className)}>
                {resolveDisplayValue(value)}
            </div>
        );
    }

    return (
        <TruncatedText
            className={cn('max-w-[12rem]', className)}
            value={value}
        />
    );
}

export function WarehouseSummaryCell({
    warehouse,
    className,
}: Readonly<{
    warehouse: WarehouseSummary;
    className?: string;
}>) {
    return (
        <SummaryCell
            primary={warehouse?.name}
            secondary={formatWarehouseCodeLabel(
                warehouse?.code,
                warehouse?.branch?.name,
            )}
            className={className}
        />
    );
}

export function StatusBadgeCell({
    value,
    variant,
}: Readonly<{
    value: string | null;
    variant?: ComponentProps<typeof Badge>['variant'];
}>) {
    const { t } = useTranslation();
    // Tone default dari peta status→tone terpusat (W4-01/W4-02);
    // pemakai lama tetap bisa override lewat `getVariant`.
    const resolvedVariant = variant ?? statusBadgeVariant(value);
    const translationKey = statusTranslationKey(value);
    const label = translationKey ? t(translationKey) : formatStatusLabel(value);

    return <Badge variant={resolvedVariant}>{label}</Badge>;
}

function resolveReportColumnId({
    id,
    accessorKey,
    header,
}: {
    id?: string;
    accessorKey?: string;
    header: TranslatableLabel;
}): string {
    if (id) {
        return id;
    }

    if (accessorKey) {
        return accessorKey.replaceAll('.', '_');
    }

    return labelFallbackText(header).toLowerCase().replaceAll(/\s+/g, '_');
}

function createReportDisplayColumn<TData>({
    id,
    accessorKey,
    header,
    sortable,
    align = 'left',
    renderCell,
    mobile,
    mobileLabel,
}: ReportDisplayColumnOptions<TData>): ColumnDef<TData> {
    const cell = ({ row }: CellContext<TData, unknown>) =>
        renderCell(row.original);
    const columnId = resolveReportColumnId({
        id,
        accessorKey,
        header,
    });
    // Simpan label header yang dapat diterjemahkan agar ringkasan total
    // (mis. di ponsel) memakai judul kolom yang sama, bukan teks Inggris.
    const columnMeta = {
        ...(align === 'right' ? { numeric: true } : {}),
        headerLabel: header,
        ...(mobile !== undefined ? { mobile } : {}),
        ...(mobileLabel !== undefined ? { mobileLabel } : {}),
    };

    if (sortable && accessorKey) {
        return {
            id: columnId,
            accessorKey,
            cell,
            meta: columnMeta,
            ...createSortingHeader(header, { align }),
        };
    }

    const plainHeader = () => <LabelText label={header} />;
    const alignedHeader =
        align === 'right'
            ? () => (
                  <div className="text-right">
                      <LabelText label={header} />
                  </div>
              )
            : plainHeader;

    if (accessorKey) {
        return {
            id: columnId,
            accessorKey,
            enableSorting: false,
            meta: columnMeta,
            header: alignedHeader,
            cell,
        };
    }

    return {
        id: columnId,
        meta: columnMeta,
        enableSorting: false,
        header: alignedHeader,
        cell,
    };
}

export function createReportSummaryColumn<TData>(
    options: SummaryColumnOptions<TData>,
): ColumnDef<TData> {
    return createReportDisplayColumn({
        id: options.id,
        accessorKey: options.accessorKey,
        header: options.header,
        sortable: options.sortable,
        mobile: options.mobile,
        mobileLabel: options.mobileLabel,
        renderCell: (row) => (
            <SummaryCell
                primary={options.getPrimary(row)}
                secondary={options.getSecondary(row)}
                className={options.className}
            />
        ),
    });
}

export function createReportTextColumn<TData>(
    options: TextColumnOptions<TData>,
): ColumnDef<TData> {
    const align = options.align ?? 'left';
    return createReportDisplayColumn({
        id: options.id,
        accessorKey: options.accessorKey,
        header: options.header,
        sortable: options.sortable,
        align,
        mobile: options.mobile,
        mobileLabel: options.mobileLabel,
        renderCell: (row) => (
            <TextCell
                value={options.getValue(row)}
                className={options.className}
                numeric={align === 'right'}
            />
        ),
    });
}

export function createReportWarehouseColumn<TData>(
    options: WarehouseColumnOptions<TData>,
): ColumnDef<TData> {
    return createReportDisplayColumn({
        id: options.id,
        accessorKey: options.accessorKey,
        header: options.header,
        sortable: options.sortable,
        renderCell: (row) => (
            <WarehouseSummaryCell
                warehouse={options.getWarehouse(row)}
                className={options.className}
            />
        ),
    });
}

export function createReportStatusBadgeColumn<TData>(
    options: StatusBadgeColumnOptions<TData>,
): ColumnDef<TData> {
    const columnId = resolveReportColumnId({
        id: options.id,
        accessorKey: options.accessorKey,
        header: options.header,
    });

    return {
        id: columnId,
        accessorKey: options.accessorKey,
        meta: {
            headerLabel: options.header,
            ...(options.mobile !== undefined
                ? { mobile: options.mobile, mobileCardVisible: true }
                : {}),
            ...(options.mobileLabel !== undefined
                ? { mobileLabel: options.mobileLabel }
                : {}),
        },
        ...createSortingHeader(options.header),
        cell: ({ row }: CellContext<TData, unknown>) => (
            <StatusBadgeCell
                value={options.getValue(row.original) ?? null}
                variant={options.getVariant?.(row.original)}
            />
        ),
    };
}
