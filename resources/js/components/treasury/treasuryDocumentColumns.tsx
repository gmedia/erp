'use client';

import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { type NamedRef } from '@/types/treasury';
import {
    createActionsColumn,
    createDateColumn,
    createOptionalRelationColumn,
    createRowCurrencyAmountColumn,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

type TreasuryRow = {
    status: string;
    currency: string;
    employee: NamedRef | null;
};

const isDraft = (row: { status: string }) => row.status === 'draft';

interface TreasuryDocumentColumnsOptions<T extends TreasuryRow> {
    numberKey: keyof T;
    dateKey: keyof T;
    amountKey: keyof T;
    labels: {
        number: TranslatableLabel;
        employee: TranslatableLabel;
        date: TranslatableLabel;
        amount: TranslatableLabel;
        status: TranslatableLabel;
    };
    /** Sel dua baris di bawah nomor dokumen. */
    description: (row: T) => string;
    onEdit?: (row: T) => void;
    onDelete?: (row: T) => void;
}

/**
 * Kolom daftar dokumen Treasury (uang muka, klaim beban): nomor, karyawan, tanggal, nominal,
 * status, dan aksi. Dipakai bersama agar kedua daftar identik dan kartu ponsel lengkap.
 */
export function createTreasuryDocumentColumns<T extends TreasuryRow>({
    numberKey,
    dateKey,
    amountKey,
    labels,
    description,
    onEdit,
    onDelete,
}: Readonly<TreasuryDocumentColumnsOptions<T>>): ColumnDef<T>[] {
    return [
        createTextColumn<T>({
            accessorKey: numberKey,
            label: labels.number,
            primary: true,
            mobile: 'title',
            description,
        }),
        createOptionalRelationColumn<T>({
            id: 'employee',
            label: labels.employee,
            mobile: 'detail',
            relation: (row) => row.employee,
            wildcard: '-',
        }),
        createDateColumn<T>({
            accessorKey: dateKey,
            label: labels.date,
            mobile: 'detail',
        }),
        createRowCurrencyAmountColumn<T>({
            accessorKey: amountKey,
            label: labels.amount,
            mobile: 'amount',
        }),
        createStatusBadgeColumn<T>({
            accessorKey: 'status',
            label: labels.status,
            mobile: 'badge',
        }),
        // Ubah dan hapus hanya untuk draf; dokumen lain memakai aksi workflow di dialog detail.
        createActionsColumn<T>({
            onEdit,
            onDelete,
            canEdit: isDraft,
            canDelete: isDraft,
        }),
    ];
}
