'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import type {
    MobileColumnLabel,
    MobileColumnMeta,
    MobileColumnRole,
} from '@/types/table';
import {
    type CustomTableMeta,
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
    status: DocumentField<T> & {
        render?: (row: T) => ReactNode;
    };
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

function createStatusColumn<T>(
    spec: DocumentField<T> & {
        render?: (row: T) => ReactNode;
    },
): ColumnDef<T> {
    if (spec.render) {
        return {
            accessorKey: spec.accessorKey as string,
            meta: { mobile: 'badge', mobileLabel: spec.label },
            ...createSortingHeader(spec.label),
            cell: ({ row }) => spec.render?.(row.original),
        };
    }

    return createStatusBadgeColumn<T>({
        accessorKey: spec.accessorKey,
        label: spec.label,
        mobile: 'badge',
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
                // Isi kolom hanya kode 3 huruf; tombol sortir melebarkan header ~100px dan
                // mendorong kolom total sticky menimpa header Status pada 1440px.
                enableSorting: false,
            }),
        );
    }

    columns.push(
        createStatusColumn<T>(options.status),
        createTotalColumn<T>(options.total),
        ...(options.trailingDetails ?? []).map((spec) =>
            createDetailColumn<T>(spec),
        ),
    );

    return columns;
}

/**
 * Meta kolom untuk daftar kartu ponsel. Dipusatkan agar berkas kolom tidak
 * mengulang blok `{ mobile, mobileLabel }` identik (SonarCloud duplikasi).
 */
export function mobileCardMeta(
    mobile: MobileColumnRole,
    mobileLabel?: MobileColumnLabel,
): MobileColumnMeta {
    return {
        mobile,
        ...(mobileLabel === undefined ? {} : { mobileLabel }),
    };
}

/** Salin definisi kolom lalu tambahkan peran kartu ponsel. */
export function withMobileCardMeta<T>(
    column: ColumnDef<T>,
    mobile: MobileColumnRole,
    mobileLabel?: MobileColumnLabel,
): ColumnDef<T> {
    return {
        ...column,
        meta: { ...column.meta, ...mobileCardMeta(mobile, mobileLabel) },
    };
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
                <StatusBadgeLabel status={row.original.status} />
            ),
        },
        createActionsColumn<T>(),
    ];
}

type BranchRow = { branch?: { name?: string | null } | null };

/**
 * Detail cabang standar untuk kartu dokumen keuangan. Dipakai lintas modul agar
 * blok `leadingDetails` tidak diduplikasi di setiap definisi kolom.
 */
export function createBranchDetail<T extends BranchRow>(): DocumentDetail<T> {
    return {
        kind: 'text',
        accessorKey: 'branch' as keyof T,
        label: BRANCH_LABEL,
        mobile: 'detail',
        render: (row) => <div>{row.branch?.name ?? '-'}</div>,
    };
}

type NamedParty = { name?: string | null };

/**
 * Relasi pihak (pelanggan/pemasok) standar: render nama atau '-' bila kosong.
 * Pemanggil hanya menyuplai accessor, label, dan pengambil relasi.
 */
export function createPartyRelation<T>(options: {
    accessorKey: keyof T;
    label: TranslatableLabel;
    party: (row: T) => NamedParty | null | undefined;
}): DocumentRelation<T> {
    return {
        accessorKey: options.accessorKey,
        label: options.label,
        render: (row) => <div>{options.party(row)?.name ?? '-'}</div>,
    };
}

/** Field status dokumen standar (accessor `status`). */
export function createDocumentStatus<T>(): DocumentField<T> {
    return { accessorKey: 'status' as keyof T, label: STATUS_LABEL };
}

/** Detail badge berlabel, mis. metode bayar atau alasan. */
export function createLabelBadgeDetail<T>(options: {
    accessorKey: keyof T;
    label: TranslatableLabel;
    value: (row: T) => string | null | undefined;
}): DocumentDetail<T> {
    return {
        kind: 'badge',
        accessorKey: options.accessorKey,
        label: options.label,
        mobile: 'detail',
        render: (row) => (
            <Badge variant="outline">
                {formatStatusLabel(options.value(row))}
            </Badge>
        ),
    };
}

type PaymentMethodRow = { payment_method?: string | null };

/** Detail metode bayar standar untuk dokumen pembayaran (AP/AR). */
export function createPaymentMethodDetail<
    T extends PaymentMethodRow,
>(): DocumentDetail<T> {
    return createLabelBadgeDetail<T>({
        accessorKey: 'payment_method' as keyof T,
        label: { key: 'column.payment_method', fallback: 'Payment Method' },
        value: (row) => row.payment_method,
    });
}

/** Detail jatuh tempo standar (accessor `due_date`). */
export function createDueDateDetail<T>(): DocumentDetail<T> {
    return {
        kind: 'date',
        accessorKey: 'due_date' as keyof T,
        label: { key: 'column.due_date', fallback: 'Due Date' },
        mobile: 'detail',
    };
}

/** Detail nominal standar; peran kartu dan sel kustom dapat disesuaikan. */
export function createAmountDetail<T>(options: {
    accessorKey: keyof T;
    label: TranslatableLabel;
    mobile: MobileColumnRole;
    render?: (row: T) => ReactNode;
}): DocumentDetail<T> {
    return {
        kind: 'amount',
        accessorKey: options.accessorKey,
        label: options.label,
        mobile: options.mobile,
        render: options.render,
    };
}

/**
 * Kolom aksi kustom per modul (mis. `*RowActions`) dengan cast meta terpusat,
 * sehingga definisi kolom tidak mengulang boilerplate `table.options.meta`.
 */
export function createCustomActionsColumn<T>(
    renderActions: (item: T, meta: CustomTableMeta<T> | undefined) => ReactNode,
): ColumnDef<T> {
    return {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) =>
            renderActions(
                row.original,
                table.options.meta as CustomTableMeta<T> | undefined,
            ),
    };
}
