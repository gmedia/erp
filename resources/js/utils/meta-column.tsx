import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import type { MobileColumnRole } from '@/types/table';
import type { CellContext, ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export interface MetaColumnOptions<T> {
    id: string;
    /** Kunci properti atau fungsi akses nilai kolom. */
    accessor: (keyof T & string) | ((row: T) => unknown);
    label: TranslatableLabel;
    mobile: MobileColumnRole;
    cell: (context: CellContext<T, unknown>) => ReactNode;
}

/**
 * Kolom tabel dengan header berlabel + meta kartu ponsel (label header = label kartu).
 * Dipakai lintas modul (lembur, langganan) agar blok kolom 18 baris tidak diduplikasi.
 */
export function createMetaColumn<T>({
    id,
    accessor,
    label,
    mobile,
    cell,
}: MetaColumnOptions<T>): ColumnDef<T> {
    const base = {
        id,
        header: () => <LabelText label={label} />,
        meta: { headerLabel: label, mobileLabel: label, mobile },
        cell,
    };

    return typeof accessor === 'function'
        ? { ...base, accessorFn: accessor }
        : { ...base, accessorKey: accessor };
}
