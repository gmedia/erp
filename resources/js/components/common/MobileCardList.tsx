'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import type { MobileColumnLabel, MobileColumnRole } from '@/types/table';
import type { Column, Row, Table } from '@tanstack/react-table';
import { flexRender } from '@tanstack/react-table';
import * as React from 'react';
import { useNavigate } from 'react-router-dom';

const DETAIL_LIMIT = 3;
const SKELETON_ROWS = [
    'mobile-card-skeleton-1',
    'mobile-card-skeleton-2',
    'mobile-card-skeleton-3',
    'mobile-card-skeleton-4',
    'mobile-card-skeleton-5',
];

interface MobileCardListProps<T> {
    table: Table<T>;
    isLoading?: boolean;
    emptyState?: React.ReactNode;
    onView?: (item: T) => void;
    viewPath?: (item: T) => string;
    renderActions: (item: T) => React.ReactNode;
    // Konten selebar kartu di bawah detail (mis. checksum panjang utuh). Opsional.
    renderExtra?: (item: T) => React.ReactNode;
    /** Batas baris detail kartu; default 3 agar kartu tetap ringkas. */
    detailLimit?: number;
}

function getMobileRole<T>(
    column: Column<T, unknown>,
): MobileColumnRole | undefined {
    return (column.columnDef.meta as { mobile?: MobileColumnRole } | undefined)
        ?.mobile;
}

function getMobileLabel<T>(column: Column<T, unknown>): MobileColumnLabel {
    const meta = column.columnDef.meta as
        { mobileLabel?: MobileColumnLabel } | undefined;
    return meta?.mobileLabel ?? column.id;
}

function humanizeColumnId(columnId: string): string {
    return columnId
        .split(/[._]/)
        .filter(Boolean)
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

function renderCell<T>(row: Row<T>, column: Column<T, unknown>) {
    const cell = row.getAllCells().find((item) => item.column.id === column.id);
    if (!cell) return null;
    return flexRender(column.columnDef.cell, cell.getContext());
}

function MobileCardSkeleton() {
    return (
        <div className="space-y-2 rounded-xl bg-card p-3">
            <Skeleton className="h-4 w-2/3 bg-muted" />
            <Skeleton className="h-3 w-1/3 bg-muted" />
            <div className="flex items-center justify-between gap-3 pt-1">
                <Skeleton className="h-5 w-16 bg-muted" />
                <Skeleton className="h-4 w-24 bg-muted" />
            </div>
            <Skeleton className="h-3 w-full bg-muted" />
        </div>
    );
}

export function MobileCardList<T>({
    table,
    isLoading,
    emptyState,
    onView,
    viewPath,
    renderActions,
    renderExtra,
    detailLimit = DETAIL_LIMIT,
}: Readonly<MobileCardListProps<T>>) {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const rows = table.getRowModel().rows;
    const columns = table.getAllLeafColumns().filter((column) => {
        const meta = column.columnDef.meta as
            | { mobile?: MobileColumnRole; mobileCardVisible?: boolean }
            | undefined;
        if (!meta?.mobile || meta.mobile === 'hidden') return false;
        return column.getIsVisible() || meta.mobileCardVisible === true;
    });

    const titleColumn = columns.find(
        (column) => getMobileRole(column) === 'title',
    );
    const subtitleColumn = columns.find(
        (column) => getMobileRole(column) === 'subtitle',
    );
    const badgeColumns = columns.filter(
        (column) => getMobileRole(column) === 'badge',
    );
    const amountColumn = columns.find(
        (column) => getMobileRole(column) === 'amount',
    );
    const detailColumns = columns
        .filter((column) => getMobileRole(column) === 'detail')
        .slice(0, detailLimit);

    // Samakan dengan aksi "Lihat": bila baris punya halaman profil
    // (`viewPath`, mis. Aset), ketuk kartu membuka halaman itu; jika tidak,
    // pakai dialog Lihat (`onView`).
    const openCard = (item: T) => {
        if (viewPath) {
            void navigate(viewPath(item));
            return;
        }
        if (onView) {
            onView(item);
        }
    };
    const canOpen = Boolean(onView || viewPath);

    if (isLoading) {
        return (
            <div
                className="w-full space-y-2"
                data-testid="mobile-card-list"
                aria-busy="true"
            >
                {SKELETON_ROWS.map((key) => (
                    <MobileCardSkeleton key={key} />
                ))}
            </div>
        );
    }

    if (rows.length === 0) {
        return (
            <div
                className="w-full rounded-xl bg-card p-6 text-center text-sm text-muted-foreground"
                data-testid="mobile-card-list"
            >
                {emptyState ?? t('table.no_results')}
            </div>
        );
    }

    return (
        <div
            className="w-full min-w-0 space-y-2"
            data-testid="mobile-card-list"
        >
            {rows.map((row) => (
                <article
                    key={row.id}
                    className="w-full min-w-0 cursor-pointer rounded-xl bg-card p-3 text-card-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    data-testid="mobile-card"
                    onClick={() => openCard(row.original)}
                    onKeyDown={(event) => {
                        if (!canOpen) return;
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            openCard(row.original);
                        }
                    }}
                    role={canOpen ? 'button' : undefined}
                    tabIndex={canOpen ? 0 : undefined}
                >
                    <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0 flex-1">
                            {titleColumn ? (
                                <div
                                    className="min-w-0 text-sm font-medium text-foreground"
                                    data-testid="mobile-card-title"
                                >
                                    {renderCell(row, titleColumn)}
                                </div>
                            ) : null}
                            {subtitleColumn ? (
                                <div
                                    className="mt-0.5 min-w-0 truncate text-xs text-muted-foreground"
                                    data-testid="mobile-card-subtitle"
                                >
                                    {renderCell(row, subtitleColumn)}
                                </div>
                            ) : null}
                        </div>
                        <div
                            className="shrink-0"
                            data-testid="mobile-card-actions"
                            onClick={(event) => event.stopPropagation()}
                            onKeyDown={(event) => event.stopPropagation()}
                        >
                            {renderActions(row.original)}
                        </div>
                    </div>

                    {badgeColumns.length > 0 || amountColumn ? (
                        <div className="mt-2 flex min-w-0 flex-wrap items-center gap-1.5">
                            {badgeColumns.map((column) => (
                                <div key={column.id} className="min-w-0">
                                    {renderCell(row, column)}
                                </div>
                            ))}
                            {amountColumn ? (
                                <div
                                    className="ml-auto min-w-0 text-right text-sm font-semibold tabular-nums"
                                    data-testid="mobile-card-amount"
                                >
                                    {renderCell(row, amountColumn)}
                                </div>
                            ) : null}
                        </div>
                    ) : null}

                    {detailColumns.length > 0 ? (
                        <dl className="mt-2 space-y-1 border-t border-border/60 pt-2 text-xs">
                            {detailColumns.map((column) => {
                                const label = getMobileLabel(column);
                                return (
                                    <div
                                        key={column.id}
                                        className="flex min-w-0 items-baseline justify-between gap-3"
                                    >
                                        <dt className="shrink-0 text-muted-foreground">
                                            {typeof label === 'string' ? (
                                                humanizeColumnId(label)
                                            ) : (
                                                <LabelText label={label} />
                                            )}
                                        </dt>
                                        <dd className="min-w-0 truncate text-right text-foreground">
                                            {renderCell(row, column)}
                                        </dd>
                                    </div>
                                );
                            })}
                        </dl>
                    ) : null}

                    {renderExtra ? (
                        <div
                            className="mt-2 min-w-0"
                            data-testid="mobile-card-extra"
                        >
                            {renderExtra(row.original)}
                        </div>
                    ) : null}
                </article>
            ))}
        </div>
    );
}
