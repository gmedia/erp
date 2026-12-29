'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { cn } from '@/lib/utils';
import type { MobileColumnRole } from '@/types/table';
import { formatDate } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

type FinanceColumnAccessor<T> =
    | { accessorKey: Extract<keyof T, string> }
    | { accessorFn: (item: T) => unknown };

type FinanceColumnOptions<T> = FinanceColumnAccessor<T> & {
    id: string;
    label: TranslatableLabel;
    mobile: MobileColumnRole;
    cell: (item: T) => ReactNode;
    /** Kolom angka: judul dan isi rata kanan. */
    numeric?: boolean;
    /** Kolom identitas baris (nomor dokumen). */
    identity?: boolean;
};

/** Label kolom dengan kunci `<i18nPrefix>.column.<key>`; `fallback` dipakai bila kamus kosong. */
export function financeColumnLabel(
    i18nPrefix: string,
    key: string,
    fallback: string,
): TranslatableLabel {
    return { key: `${i18nPrefix}.column.${key}`, fallback };
}

/**
 * Kolom tabel Kontrabon/Giro Mundur: judul, meta kartu ponsel (`mobile`), dan
 * isi sel dirakit satu kali di sini agar daftar kolom modul tetap ringkas.
 */
export function financeColumn<T>({
    id,
    label,
    mobile,
    cell,
    numeric = false,
    identity = false,
    ...accessor
}: Readonly<FinanceColumnOptions<T>>): ColumnDef<T> {
    return {
        id,
        ...accessor,
        header: () =>
            numeric ? (
                <div className="text-right">
                    <LabelText label={label} />
                </div>
            ) : (
                <LabelText label={label} />
            ),
        meta: {
            headerLabel: label,
            mobileLabel: label,
            mobile,
            ...(identity ? { identity: true } : {}),
            ...(numeric ? { numeric: true, align: 'right' } : {}),
        },
        cell: ({ row }) => cell(row.original),
    };
}

/** Kolom aksi kosong: isinya disuntikkan `DataTable` lewat `getExtraActionItems`. */
export function financeActionsColumn<T>(): ColumnDef<T> {
    return { id: 'actions', enableHiding: false, size: 56 };
}

export function FinanceDateCell({
    value,
}: Readonly<{ value: string | null | undefined }>) {
    return (
        <span className="text-xs whitespace-nowrap">
            {formatDate(value, { fallback: '—' })}
        </span>
    );
}

export function FinanceAmountCell({
    children,
}: Readonly<{ children: ReactNode }>) {
    return (
        <div className="text-right font-medium whitespace-nowrap tabular-nums">
            {children}
        </div>
    );
}

export function FinanceCounterpartyCell({
    name,
    branchName,
    className,
}: Readonly<{
    name: string;
    branchName: string | null | undefined;
    className?: string;
}>) {
    return (
        <span
            className={cn(
                'flex max-w-44 min-w-0 flex-col max-md:max-w-none',
                className,
            )}
        >
            <span className="truncate" title={name}>
                {name}
            </span>
            {branchName ? (
                <span className="truncate text-xs text-muted-foreground">
                    {branchName}
                </span>
            ) : null}
        </span>
    );
}
