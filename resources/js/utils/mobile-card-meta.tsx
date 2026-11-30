'use client';

import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel, statusBadgeVariant } from '@/lib/status-badge';
import type { MobileColumnRole } from '@/types/table';
import {
    createActionsColumn,
    createDateColumn,
    createEmailColumn,
    createPhoneColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export type DocumentField<T> = {
    accessorKey: keyof T;
    label: TranslatableLabel;
};

export type DocumentRelation<T> = DocumentField<T> & {
    /** Render relasi (mis. nama pemasok/pelanggan) tanpa perlu logika kolom. */
    render: (row: T) => ReactNode;
};

export type DocumentDetailKind = 'text' | 'date' | 'badge' | 'amount';

export type DocumentDetail<T> = DocumentField<T> & {
    kind: DocumentDetailKind;
    /** Peran kolom di kartu ponsel (lihat types/table.ts). */
    mobile: MobileColumnRole;
    /** Sel kustom; bila kosong dipakai renderer sesuai `kind`. */
    render?: (row: T) => ReactNode;
};

export type DocumentTotal<T> = DocumentField<T> & {
    /** Sel kustom untuk nominal utama; default memakai format mata uang baris. */
    render?: (row: T) => ReactNode;
};

export type CreateDocumentColumnsOptions<T> = {
    /** Nomor/kode dokumen — judul kartu. */
    number: DocumentField<T>;
    /** Pihak terkait (pemasok/pelanggan) — subjudul kartu. */
    party: DocumentRelation<T>;
    /** Tanggal utama dokumen. */
    date: DocumentField<T>;
    /** Status dokumen — badge kartu. */
    status: DocumentField<T>;
    /** Nominal utama — amount kartu. */
    total: DocumentTotal<T>;
    /** Detail sebelum tanggal (mis. cabang). */
    leadingDetails?: DocumentDetail<T>[];
    /** Detail setelah tanggal (mis. jatuh tempo, metode bayar, alasan). */
    extraDetails?: DocumentDetail<T>[];
    /** Detail setelah nominal utama (mis. sisa tagihan). */
    trailingDetails?: DocumentDetail<T>[];
    /** Tampilkan kolom mata uang tersembunyi sebelum badge status. */
    currency?: boolean;
};

function createRelationColumn<T>(
    spec: DocumentRelation<T>,
    mobile: MobileColumnRole,
): ColumnDef<T> {
    return {
        accessorKey: spec.accessorKey as string,
        meta: { mobile, mobileLabel: spec.label },
        ...createSortingHeader(spec.label),
        cell: ({ row }) => spec.render(row.original),
    };
}

function createAmountColumn<T>(spec: DocumentDetail<T>): ColumnDef<T> {
    return {
        accessorKey: spec.accessorKey as string,
        meta: {
            numeric: true,
            headerLabel: spec.label,
            mobile: spec.mobile,
            mobileLabel: spec.label,
        },
        ...createSortingHeader(spec.label, { align: 'right' }),
        cell: ({ row }) => (
            <div className="text-right whitespace-nowrap max-md:min-w-[7.5rem]">
                {formatCurrencyByRegionalSettings(
                    row.getValue(spec.accessorKey as string) as string | number,
                    {
                        locale: FORMAT_LOCALE,
                        currency:
                            (row.original as { currency?: string | null })
                                .currency || undefined,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    },
                )}
            </div>
        ),
    };
}

function createDetailColumn<T>(spec: DocumentDetail<T>): ColumnDef<T> {
    if (spec.render) {
        const isAmount = spec.kind === 'amount';
        return {
            accessorKey: spec.accessorKey as string,
            meta: {
                ...(isAmount ? { numeric: true } : {}),
                mobile: spec.mobile,
                mobileLabel: spec.label,
            },
            ...createSortingHeader(
                spec.label,
                isAmount ? { align: 'right' } : {},
            ),
            cell: ({ row }) => spec.render?.(row.original),
        };
    }

    switch (spec.kind) {
        case 'date':
            return createDateColumn<T>({
                accessorKey: spec.accessorKey,
                label: spec.label,
                mobile: spec.mobile,
            });
        case 'badge':
            return createStatusBadgeColumn<T>({
                accessorKey: spec.accessorKey,
                label: spec.label,
                mobile: spec.mobile,
            });
        case 'amount':
            return createAmountColumn<T>(spec);
        case 'text':
        default:
            return createTextColumn<T>({
                accessorKey: spec.accessorKey,
                label: spec.label,
                mobile: spec.mobile,
            });
    }
}

function createTotalColumn<T>(spec: DocumentTotal<T>): ColumnDef<T> {
    if (spec.render) {
        return {
            accessorKey: spec.accessorKey as string,
            meta: {
                numeric: true,
                mobile: 'amount',
                mobileLabel: spec.label,
            },
            ...createSortingHeader(spec.label, { align: 'right' }),
            cell: ({ row }) => spec.render?.(row.original),
        };
    }

    return createAmountColumn<T>({
        kind: 'amount',
        accessorKey: spec.accessorKey,
        label: spec.label,
        mobile: 'amount',
    });
}

/**
 * Kolom bersama dokumen transaksi keuangan (nomor, pihak, tanggal, status,
 * nominal) plus detail tambahan. Dipakai lintas modul agar tampilan tabel
 * desktop dan kartu ponsel identik tanpa menduplikasi definisi kolom.
 */
export function createDocumentColumns<T>(
    options: CreateDocumentColumnsOptions<T>,
): ColumnDef<T>[] {
    const columns: ColumnDef<T>[] = [
        createTextColumn<T>({
            accessorKey: options.number.accessorKey,
            label: options.number.label,
            primary: true,
            mobile: 'title',
        }),
        createRelationColumn<T>(options.party, 'subtitle'),
        ...(options.leadingDetails ?? []).map((spec) =>
            createDetailColumn<T>(spec),
        ),
        createDateColumn<T>({
            accessorKey: options.date.accessorKey,
            label: options.date.label,
            mobile: 'detail',
        }),
        ...(options.extraDetails ?? []).map((spec) =>
            createDetailColumn<T>(spec),
        ),
    ];

    if (options.currency) {
        columns.push(
            createTextColumn<T>({
                accessorKey: 'currency' as keyof T,
                label: { key: 'column.currency', fallback: 'Currency' },
                mobile: 'hidden',
            }),
        );
    }

    columns.push(
        createStatusBadgeColumn<T>({
            accessorKey: options.status.accessorKey,
            label: options.status.label,
            mobile: 'badge',
        }),
        createTotalColumn<T>(options.total),
        ...(options.trailingDetails ?? []).map((spec) =>
            createDetailColumn<T>(spec),
        ),
    );

    return columns;
}

/** Minimal shape shared by "party" rows (customers, suppliers). */
type PartyRow = {
    name: string;
    email: string;
    phone: string | null;
    status: string;
};

type PartyCell<T> = (props: { row: { original: T } }) => ReactNode;

type PartyColumnOptions<T> = {
    branch: { accessorKey: string; cell: PartyCell<T> };
    category: { accessorKey: string; cell: PartyCell<T> };
};

const BRANCH_LABEL: TranslatableLabel = {
    key: 'column.branch',
    fallback: 'Branch',
};
const CATEGORY_LABEL: TranslatableLabel = {
    key: 'column.category',
    fallback: 'Category',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'column.status',
    fallback: 'Status',
};

/**
 * Shared mobile-card column layout for "party" entities (name/email/phone,
 * branch, category, status). Callers only provide the branch/category accessor
 * keys and cell renderers, which differ per entity.
 */
export function createPartyColumns<T extends PartyRow>(
    options: PartyColumnOptions<T>,
): ColumnDef<T>[] {
    return [
        createSelectColumn<T>(),
        createTextColumn<T>({
            accessorKey: 'name',
            label: { key: 'column.name', fallback: 'Name' },
            primary: true,
            mobile: 'title',
        }),
        createEmailColumn<T>({
            accessorKey: 'email',
            label: { key: 'column.email', fallback: 'Email' },
            mobile: 'subtitle',
        }),
        createPhoneColumn<T>({
            accessorKey: 'phone',
            label: { key: 'column.phone', fallback: 'Phone' },
            mobile: 'hidden',
        }),
        {
            accessorKey: options.branch.accessorKey,
            meta: { mobile: 'detail', mobileLabel: BRANCH_LABEL },
            ...createSortingHeader(BRANCH_LABEL),
            cell: options.branch.cell,
        },
        {
            accessorKey: options.category.accessorKey,
            meta: { mobile: 'detail', mobileLabel: CATEGORY_LABEL },
            ...createSortingHeader(CATEGORY_LABEL),
            cell: options.category.cell,
        },
        {
            accessorKey: 'status',
            meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
            ...createSortingHeader(STATUS_LABEL),
            cell: ({ row }) => (
                <Badge variant={statusBadgeVariant(row.original.status)}>
                    {formatStatusLabel(row.original.status)}
                </Badge>
            ),
        },
        createActionsColumn<T>(),
    ];
}
