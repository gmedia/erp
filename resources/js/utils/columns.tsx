'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import {
    StatusBadgeLabel,
    StatusText,
} from '@/components/common/StatusBadgeLabel';
import {
    labelFallbackText,
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { priorityBadgeVariant, statusBadgeVariant } from '@/lib/status-badge';
import { cn, formatDate } from '@/lib/utils';
import type { MobileColumnMeta, MobileColumnRole } from '@/types/table';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { type AccessorKeyColumnDef, ColumnDef } from '@tanstack/react-table';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';
import type { ReactNode } from 'react';

function SortDirectionIcon({ sorted }: { sorted: 'asc' | 'desc' | false }) {
    if (sorted === 'asc') {
        return <ArrowUp className="ml-2 h-4 w-4 shrink-0 text-foreground" />;
    }
    if (sorted === 'desc') {
        return <ArrowDown className="ml-2 h-4 w-4 shrink-0 text-foreground" />;
    }
    return (
        <ArrowUpDown className="ml-2 h-4 w-4 shrink-0 text-muted-foreground" />
    );
}

// Type definitions for better type safety
export type ColumnBuilderOptions<T = Record<string, unknown>> = {
    accessorKey: keyof T;
    label: TranslatableLabel;
    id?: string;
    enableSorting?: boolean;
    className?: string;
    /** Peran kolom di daftar kartu ponsel (lihat types/table.ts). */
    mobile?: MobileColumnRole;
    /** Label detail di kartu; default memakai `label`. */
    mobileLabel?: TranslatableLabel;
};

export interface CustomTableMeta<T> extends MobileColumnMeta {
    onView?: (item: T) => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    viewPath?: (item: T) => string;
    canEdit?: (item: T) => boolean;
    canDelete?: (item: T) => boolean;
    [key: string]: unknown;
}

function mobileMeta(
    label: TranslatableLabel,
    options: Pick<ColumnBuilderOptions, 'mobile' | 'mobileLabel'>,
): MobileColumnMeta {
    return {
        mobileLabel: options.mobileLabel ?? label,
        ...(options.mobile ? { mobile: options.mobile } : {}),
    };
}

function createBaseColumn<T>(
    options: Pick<
        ColumnBuilderOptions<T>,
        'accessorKey' | 'label' | 'id' | 'mobile' | 'mobileLabel'
    >,
    cell: ColumnDef<T>['cell'],
    metaExtras: Record<string, unknown> = {},
): AccessorKeyColumnDef<T> {
    const { accessorKey, label, id, mobile, mobileLabel } = options;

    return {
        ...(id ? { id } : {}),
        accessorKey: accessorKey as string,
        meta: {
            headerLabel: label,
            ...metaExtras,
            ...mobileMeta(label, { mobile, mobileLabel }),
        },
        cell,
    };
}

function finalizeColumn<T, TBase extends ColumnDef<T>>(
    baseColumn: TBase,
    label: TranslatableLabel,
    enableSorting: boolean,
    align?: 'left' | 'right',
): ColumnDef<T> {
    if (enableSorting) {
        return Object.assign(
            {},
            baseColumn,
            createSortingHeader(label, align === 'right' ? { align } : {}),
        );
    }

    return Object.assign({}, baseColumn, {
        enableSorting: false,
        header: () =>
            align === 'right' ? (
                <div className="text-right">
                    <LabelText label={label} />
                </div>
            ) : (
                <LabelText label={label} />
            ),
    });
}

export type DateColumnOptions<T = Record<string, unknown>> =
    ColumnBuilderOptions<T> & {
        dateFormat?: string;
        locale?: string;
    };

export type CurrencyColumnOptions<T = Record<string, unknown>> =
    ColumnBuilderOptions<T> & {
        currency?: string;
        locale?: string;
        minimumFractionDigits?: number;
        maximumFractionDigits?: number;
        /** Tandai kolom sebagai numerik agar perataan tabel konsisten. */
        numeric?: boolean;
    };

export type NumberColumnOptions<T = Record<string, unknown>> =
    ColumnBuilderOptions<T> & {
        locale?: string;
        minimumFractionDigits?: number;
        maximumFractionDigits?: number;
        /** Teks pengganti bila nilai kosong/tidak valid; default `-`. */
        fallback?: string;
        /** Nilai sel turunan (mis. null → 0); default dari accessorKey. */
        getValue?: (row: T) => unknown;
    };

export type LinkColumnOptions<T = Record<string, unknown>> =
    ColumnBuilderOptions<T> & {
        linkType: 'email' | 'phone' | 'url';
        linkClassName?: string;
    };

export type ActionsColumnOptions<T = Record<string, unknown>> = {
    onEdit?: (row: T) => void;
    onDelete?: (row: T) => void;
    onView?: (row: T) => void;
    viewPath?: (row: T) => string;
    enableHiding?: boolean;
    /** Sembunyikan Edit bila predikat false (mis. hanya status draft). */
    canEdit?: (row: T) => boolean;
    /** Sembunyikan Delete bila predikat false. */
    canDelete?: (row: T) => boolean;
};

// Helper function to create sorting header
export function createSortingHeader(
    label: TranslatableLabel,
    options: { align?: 'left' | 'right' } = {},
) {
    const isRight = options.align === 'right';
    const testIdSource = labelFallbackText(label);
    return {
        header: ({
            column,
        }: {
            column: {
                toggleSorting: (value: boolean) => void;
                getIsSorted: () => 'asc' | 'desc' | false;
            };
        }) => (
            <div className={cn(isRight && 'flex justify-end')}>
                <Button
                    variant="ghost"
                    className={cn(
                        'text-sm font-medium',
                        isRight
                            ? 'ml-auto h-8 shrink-0 justify-end px-0 has-[>svg]:px-0'
                            : '-ml-2 h-8 px-2',
                    )}
                    onClick={() =>
                        column.toggleSorting(column.getIsSorted() === 'asc')
                    }
                    data-testid={`sort-${testIdSource.toLowerCase().replaceAll(/\s+/g, '-')}`}
                    data-sort-state={column.getIsSorted() || 'none'}
                >
                    <span
                        className={cn(
                            isRight
                                ? 'shrink-0 text-right whitespace-nowrap'
                                : 'block max-w-full min-w-0 truncate text-left',
                        )}
                    >
                        <LabelText label={label} />
                    </span>
                    <SortDirectionIcon sorted={column.getIsSorted()} />
                </Button>
            </div>
        ),
    };
}

// Basic text column with optional sorting
export function createTextColumn<T = Record<string, unknown>>(
    options: ColumnBuilderOptions<T> & {
        /** Sel utama baris (nama/kode dokumen): teks tebal (§0.4). */
        primary?: boolean;
        /** Baris meta kecil di bawah teks utama (sel dua baris, §0.4). */
        description?: (row: T) => ReactNode;
        /** Nilai teks turunan; default dari accessorKey. */
        getValue?: (row: T) => unknown;
    },
): ColumnDef<T> {
    const {
        accessorKey,
        label,
        enableSorting = true,
        primary = false,
        description,
        getValue,
    } = options;

    const baseColumn = createBaseColumn<T>(options, ({ row }) => {
        const value = getValue
            ? getValue(row.original)
            : row.getValue(accessorKey as string);
        const text =
            typeof value === 'string' || typeof value === 'number'
                ? String(value)
                : '-';
        const meta = description?.(row.original);

        if (!primary && !meta) {
            return (
                <div className="max-w-56 truncate" title={text}>
                    {text}
                </div>
            );
        }

        return (
            <div className="max-w-56 min-w-0">
                <div
                    className={cn(
                        'truncate',
                        primary && 'font-medium text-foreground',
                    )}
                    title={text}
                >
                    {text}
                </div>
                {meta ? (
                    <div className="truncate text-xs text-muted-foreground">
                        {meta}
                    </div>
                ) : null}
            </div>
        );
    });

    return finalizeColumn(baseColumn, label, enableSorting);
}

// Date column with formatting
export function createDateColumn<T = Record<string, unknown>>(
    options: DateColumnOptions<T>,
): ColumnDef<T> {
    const { accessorKey, label, enableSorting = true } = options;

    const baseColumn = createBaseColumn<T>(options, ({ row }) => {
        const value = row.getValue(accessorKey as string);
        if (!value) return <div>-</div>;

        if (
            typeof value === 'string' ||
            typeof value === 'number' ||
            value instanceof Date
        ) {
            return <div>{formatDate(String(value))}</div>;
        }

        return <div>-</div>;
    });

    return finalizeColumn(baseColumn, label, enableSorting);
}

// Currency column with formatting
export function createCurrencyColumn<T = Record<string, unknown>>(
    options: CurrencyColumnOptions<T>,
): ColumnDef<T> {
    const {
        accessorKey,
        label,
        enableSorting = true,
        currency,
        locale = FORMAT_LOCALE,
        minimumFractionDigits = 0,
        maximumFractionDigits = 2,
        className = 'max-md:min-w-[7.5rem] text-right font-medium whitespace-nowrap tabular-nums',
        numeric = false,
    } = options;

    const baseColumn = createBaseColumn<T>(
        options,
        ({ row }) => {
            const value = row.getValue(accessorKey as string);
            const numValue =
                typeof value === 'number'
                    ? value
                    : Number.parseFloat(String(value));
            if (Number.isNaN(numValue)) {
                return <div className={className}>-</div>;
            }

            const formatted = formatCurrencyByRegionalSettings(numValue, {
                locale,
                currency,
                minimumFractionDigits,
                maximumFractionDigits,
            });

            return <div className={className}>{formatted}</div>;
        },
        {
            align: 'right',
            mobileTruncate: false,
            ...(numeric ? { numeric: true } : {}),
        },
    );

    return finalizeColumn(baseColumn, label, enableSorting, 'right');
}

// Number column with formatting
export function createNumberColumn<T = Record<string, unknown>>(
    options: NumberColumnOptions<T>,
): ColumnDef<T> {
    const {
        accessorKey,
        label,
        enableSorting = true,
        locale = 'en-US',
        minimumFractionDigits = 0,
        maximumFractionDigits = 2,
        className = 'text-right tabular-nums',
        fallback = '-',
        getValue,
    } = options;

    const baseColumn = createBaseColumn<T>(
        options,
        ({ row }) => {
            const rawValue = getValue
                ? getValue(row.original)
                : row.getValue(accessorKey as string);
            if (
                rawValue === null ||
                rawValue === undefined ||
                rawValue === ''
            ) {
                return <div className={className}>{fallback}</div>;
            }

            const value =
                typeof rawValue === 'number'
                    ? rawValue
                    : Number.parseFloat(String(rawValue));
            if (Number.isNaN(value)) {
                return <div className={className}>{fallback}</div>;
            }

            const formatted = formatNumberByRegionalSettings(value, {
                locale,
                minimumFractionDigits,
                maximumFractionDigits,
            });

            return <div className={className}>{formatted}</div>;
        },
        { numeric: true },
    );

    return finalizeColumn(baseColumn, label, enableSorting, 'right');
}

// Link column for email, phone, or URL
export function createLinkColumn<T = Record<string, unknown>>(
    options: LinkColumnOptions<T>,
): ColumnDef<T> {
    const {
        accessorKey,
        label,
        enableSorting = true,
        linkType,
        // Email/telepon sebagai teks biasa agar tabel tidak ramai tautan biru;
        // tetap dapat diklik (W4-12).
        linkClassName = 'text-foreground underline-offset-4 hover:underline',
    } = options;

    const getHref = (value: string) => {
        switch (linkType) {
            case 'email':
                return `mailto:${value}`;
            case 'phone':
                return `tel:${value}`;
            case 'url':
                return value.startsWith('http') ? value : `https://${value}`;
            default:
                return '#';
        }
    };

    const baseColumn = createBaseColumn<T>(options, ({ row }) => {
        const value = row.getValue(accessorKey as string) as string;
        if (!value) return <div>-</div>;

        return (
            <a href={getHref(value)} className={linkClassName}>
                {value}
            </a>
        );
    });

    return finalizeColumn(baseColumn, label, enableSorting);
}

// Email column (convenience wrapper for createLinkColumn)
export function createEmailColumn<T = Record<string, unknown>>(
    options: Omit<ColumnBuilderOptions<T>, 'accessorKey'> & {
        accessorKey: keyof T;
    },
): ColumnDef<T> {
    return createLinkColumn<T>({
        ...options,
        linkType: 'email',
    });
}

// Phone column (convenience wrapper for createLinkColumn)
export function createPhoneColumn<T = Record<string, unknown>>(
    options: Omit<ColumnBuilderOptions<T>, 'accessorKey'> & {
        accessorKey: keyof T;
    },
): ColumnDef<T> {
    return createLinkColumn<T>({
        ...options,
        linkType: 'phone',
    });
}

// URL column (convenience wrapper for createLinkColumn)
export function createUrlColumn<T extends Record<string, unknown>>(
    options: Omit<ColumnBuilderOptions<T>, 'accessorKey'> & {
        accessorKey: keyof T;
    },
): ColumnDef<T> {
    return createLinkColumn<T>({
        ...options,
        linkType: 'url',
    });
}

type OptionalRelationColumnOptions<T> = {
    id: string;
    label: TranslatableLabel;
    mobile?: MobileColumnRole;
    relation: (row: T) => { name: string | null } | null | undefined;
    wildcard: TranslatableLabel;
};

export function createOptionalRelationColumn<T>({
    id,
    label,
    mobile,
    relation,
    wildcard,
}: OptionalRelationColumnOptions<T>): ColumnDef<T> {
    return {
        id,
        accessorFn: (row) => relation(row)?.name ?? '',
        header: () => <LabelText label={label} />,
        meta: {
            headerLabel: label,
            ...mobileMeta(label, { mobile }),
        },
        enableSorting: false,
        cell: ({ row }) => {
            const name = relation(row.original)?.name;
            return name ? (
                <span>{name}</span>
            ) : (
                <span className="text-muted-foreground">
                    <LabelText label={wildcard} />
                </span>
            );
        },
    };
}

// Actions column for edit/delete/view operations
export function createActionsColumn<T = Record<string, unknown>>(
    options: ActionsColumnOptions<T> = {},
): ColumnDef<T> {
    const {
        onEdit,
        onDelete,
        onView,
        viewPath,
        enableHiding = false,
        canEdit,
        canDelete,
    } = options;

    return {
        id: 'actions',
        enableHiding,
        size: 56,
        meta: {
            viewPath,
            onEdit,
            onDelete,
            canEdit,
            canDelete,
        },
        cell: ({ row }) => {
            const item = row.original;
            return (
                <GenericActions
                    item={item}
                    viewUrl={viewPath ? viewPath(item) : undefined}
                    onView={onView}
                    onEdit={
                        onEdit && (canEdit?.(item) ?? true)
                            ? () => onEdit(item)
                            : undefined
                    }
                    onDelete={
                        onDelete && (canDelete?.(item) ?? true)
                            ? () => onDelete(item)
                            : undefined
                    }
                />
            );
        },
    };
}

// Select column for row selection (checkbox)
// Note: Header checkbox removed because it's misleading with remote data source
// (only selects current page, not all data across all pages)
export function createSelectColumn<
    T = Record<string, unknown>,
>(): ColumnDef<T> {
    return {
        id: 'select',
        header: ({ table }) => (
            <Checkbox
                checked={table.getIsAllPageRowsSelected()}
                onCheckedChange={(value) =>
                    table.toggleAllPageRowsSelected(!!value)
                }
                aria-label="Select all"
                data-testid="select-all"
            />
        ),
        cell: ({ row }) => (
            <Checkbox
                checked={row.getIsSelected()}
                onCheckedChange={(value) => row.toggleSelected(!!value)}
                aria-label="Select row"
                data-testid="select-row"
            />
        ),
        enableSorting: false,
        enableHiding: false,
    };
}

// Badge column for status-like values.
// Default render memakai satu peta status→tone terpusat (lib/status-badge.ts,
// W4-01/W4-02) + shadcn Badge. `colorMap`/`defaultColor` (klas, string) masih
// didukung agar pemakai lama tidak pecah, tetapi pemakai baru sebaiknya
// memakai `variantMap` atau helper `createStatusBadgeColumn`.
export function createBadgeColumn<T = Record<string, unknown>>(
    options: ColumnBuilderOptions<T> & {
        colorMap?: Record<string, string>;
        defaultColor?: string;
        /** Peta nilai → variant Badge (menggantikan colorMap class string). */
        variantMap?: Record<string, BadgeVariant>;
        /** Override tone default (bila status tidak dikenal). */
        defaultVariant?: BadgeVariant;
        /** Humanize label (snake_case → Title Case). Default: true. */
        humanize?: boolean;
    },
): ColumnDef<T> {
    const {
        accessorKey,
        label,
        enableSorting = true,
        colorMap = {},
        defaultColor,
        variantMap,
        defaultVariant = 'outline',
        humanize = true,
    } = options;

    const baseColumn = createBaseColumn<T>(options, ({ row }) => {
        const value = row.getValue(accessorKey as string) as string;
        if (!value) return <div>-</div>;

        const label = humanize ? <StatusText status={value} /> : value;

        const variant = variantMap?.[value] ?? statusBadgeVariant(value);

        // Fallback legacy: pemakai lama yang masih melewati colorMap.
        if (colorMap[value]) {
            return (
                <span
                    className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ${colorMap[value]}`}
                >
                    {label}
                </span>
            );
        }
        if (defaultColor && !variantMap) {
            return (
                <span
                    className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ${defaultColor}`}
                >
                    {label}
                </span>
            );
        }

        return <Badge variant={variant ?? defaultVariant}>{label}</Badge>;
    });

    return finalizeColumn(baseColumn, label, enableSorting);
}

// Status badge column (satu peta status→tone terpusat, W4-01/W4-02).
export function createStatusBadgeColumn<T = Record<string, unknown>>(
    options: ColumnBuilderOptions<T> & {
        variantMap?: Record<string, BadgeVariant>;
        defaultVariant?: BadgeVariant;
        humanize?: boolean;
    },
): ColumnDef<T> {
    const { accessorKey, label, variantMap, defaultVariant, humanize } =
        options;
    return createBadgeColumn<T>({
        accessorKey,
        label,
        enableSorting: options.enableSorting,
        variantMap,
        defaultVariant,
        humanize,
        mobile: options.mobile,
        mobileLabel: options.mobileLabel,
    });
}

function createStatusTextBadgeColumn<T>(
    options: ColumnBuilderOptions<T>,
    variant: (value: string) => BadgeVariant,
): ColumnDef<T> {
    const { accessorKey, label, enableSorting = true } = options;

    const baseColumn = createBaseColumn<T>(options, ({ row }) => {
        const value = row.getValue(accessorKey as string) as string;
        if (!value) return <div>-</div>;
        return (
            <Badge variant={variant(value)}>
                <StatusText status={value} />
            </Badge>
        );
    });

    return finalizeColumn(baseColumn, label, enableSorting);
}

// Adjustment type badge column (damage/expired/..., W4-01).
export function createAdjustmentTypeBadgeColumn<T = Record<string, unknown>>(
    options: ColumnBuilderOptions<T>,
): ColumnDef<T> {
    return createStatusTextBadgeColumn(options, () => 'outline');
}

// Priority badge column (urgent/high/normal/low, W4-02).
export function createPriorityBadgeColumn<T = Record<string, unknown>>(
    options: ColumnBuilderOptions<T>,
): ColumnDef<T> {
    return createStatusTextBadgeColumn(options, priorityBadgeVariant);
}

// Simple text column without sorting (alias for createTextColumn with enableSorting: false)
export const createSimpleTextColumn = <T = Record<string, unknown>,>(
    options: Omit<ColumnBuilderOptions<T>, 'enableSorting'>,
): ColumnDef<T> => createTextColumn<T>({ ...options, enableSorting: false });

export function createRowCurrencyAmountColumn<
    T extends { currency?: string | null },
>(options: {
    accessorKey: keyof T;
    label: TranslatableLabel;
    className?: string;
    mobile?: MobileColumnRole;
    mobileLabel?: TranslatableLabel;
}): ColumnDef<T> {
    const {
        accessorKey,
        label,
        className = 'max-md:min-w-[7.5rem] text-right font-medium whitespace-nowrap tabular-nums',
        mobile,
        mobileLabel,
    } = options;

    return {
        accessorKey: accessorKey as string,
        meta: {
            numeric: true,
            headerLabel: label,
            ...mobileMeta(label, { mobile, mobileLabel }),
        },
        ...createSortingHeader(label, { align: 'right' }),
        cell: ({ row }) => (
            <div className={className}>
                {formatCurrencyByRegionalSettings(
                    row.getValue(accessorKey as string) as string | number,
                    {
                        locale: FORMAT_LOCALE,
                        currency: row.original.currency || undefined,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    },
                )}
            </div>
        ),
    };
}

export function createBooleanStatusColumn<
    T extends { is_active: boolean },
>(options: {
    label: TranslatableLabel;
    activeLabel: TranslatableLabel;
    inactiveLabel: TranslatableLabel;
    enableSorting?: boolean;
    mobile?: MobileColumnRole;
    mobileLabel?: TranslatableLabel;
}): ColumnDef<T> {
    const {
        label,
        activeLabel,
        inactiveLabel,
        enableSorting = false,
        mobile,
        mobileLabel,
    } = options;

    const baseColumn: ColumnDef<T> = {
        id: 'is_active',
        accessorFn: (row) => (row.is_active ? 'active' : 'inactive'),
        meta: {
            headerLabel: label,
            ...mobileMeta(label, { mobile, mobileLabel }),
        },
        cell: ({ row }) => (
            <Badge variant={row.original.is_active ? 'success' : 'outline'}>
                <LabelText
                    label={row.original.is_active ? activeLabel : inactiveLabel}
                />
            </Badge>
        ),
    };

    return finalizeColumn(baseColumn, label, enableSorting);
}

export function createCustomColumn<T = Record<string, unknown>>(options: {
    id: string;
    label: TranslatableLabel;
    enableSorting?: boolean;
    mobile?: MobileColumnRole;
    mobileLabel?: TranslatableLabel;
    cell: (row: T) => ReactNode;
}): ColumnDef<T> {
    const {
        id,
        label,
        enableSorting = false,
        mobile,
        mobileLabel,
        cell,
    } = options;

    const baseColumn: ColumnDef<T> = {
        id,
        meta: {
            headerLabel: label,
            ...mobileMeta(label, { mobile, mobileLabel }),
        },
        cell: ({ row }) => cell(row.original),
    };

    return finalizeColumn(baseColumn, label, enableSorting);
}

export function createActiveStatusColumn<
    T extends { is_active: boolean },
>(): ColumnDef<T> {
    const label = { key: 'column.status', fallback: 'Status' };
    return {
        id: 'is_active',
        accessorFn: (row) => (row.is_active ? 'active' : 'inactive'),
        header: () => <LabelText label={label} />,
        meta: {
            headerLabel: label,
            mobile: 'badge',
            mobileLabel: label,
        },
        enableSorting: false,
        cell: ({ row }) => (
            <StatusBadgeLabel
                status={row.original.is_active ? 'active' : 'inactive'}
            />
        ),
    };
}

// Simple entity columns for basic CRUD entities (departments, positions)
export function createSimpleEntityColumns<
    T extends { name: string; created_at: string; updated_at: string },
>(): ColumnDef<T>[] {
    return [
        createSelectColumn<T>(),
        createTextColumn<T>({
            accessorKey: 'name',
            label: 'Name',
            primary: true,
            mobile: 'title',
        }),
        createDateColumn<T>({
            accessorKey: 'created_at',
            label: 'Created At',
            mobile: 'hidden',
        }),
        createDateColumn<T>({
            accessorKey: 'updated_at',
            label: 'Updated At',
            mobile: 'hidden',
        }),
        createActionsColumn<T>(),
    ];
}
