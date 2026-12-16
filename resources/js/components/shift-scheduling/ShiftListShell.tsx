'use client';

import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

import { DataTable } from '@/components/common/DataTableCore';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { paginationProps } from '@/components/common/list-table';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';

import { type Paginated, paginatorMeta } from './types';

type ListTable = {
    page: number;
    perPage: number;
    search: string;
    setPage: (page: number) => void;
    onPageSizeChange: (size: number) => void;
    onSearchChange: (value: string) => void;
    resetSearch: () => void;
};

type ListQuery<T> = {
    data?: Paginated<T>;
    isLoading: boolean;
    isError: boolean;
    refetch: () => unknown;
};

export type ShiftListShellProps<T> = {
    /** Judul halaman (dipakai juga untuk `<title>` dan `entityName`). */
    title: string;
    description: string;
    /** Tombol aksi di header (mis. "Tambah"). */
    headerActions?: ReactNode;
    /** Izin untuk melihat halaman; `false` menampilkan pesan tanpa akses. */
    canView: boolean;
    table: ListTable;
    query: ListQuery<T>;
    columns: ColumnDef<T>[];
    /** Kunci i18n untuk teks kosong, mis. `shift_scheduling.patterns.empty`. */
    emptyKey: string;
    /** Konten tambahan di atas tabel, mis. filter status. */
    toolbar?: ReactNode;
    /** Dialog form / dialog lain yang ditampilkan di luar layout. */
    dialogs?: ReactNode;
    /** Konfirmasi hapus: `null` menutup dialog. */
    deleting: { title: string; description: string } | null;
    onCloseDelete: () => void;
    onConfirmDelete: () => void;
};

/**
 * Kerangka halaman daftar modul Shift Scheduling: guard izin, header, banner
 * error dengan retry, tabel bepaginasi, teks kosong, dan konfirmasi hapus.
 * Dipakai bersama agar pola yang sama tidak diduplikasi per halaman.
 */
export function ShiftListShell<T>({
    title,
    description,
    headerActions,
    canView,
    table,
    query,
    columns,
    emptyKey,
    toolbar,
    dialogs,
    deleting,
    onCloseDelete,
    onConfirmDelete,
}: ShiftListShellProps<T>) {
    const { t } = useTranslation();

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{title}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const rows = query.data?.data ?? [];
    const pagination = paginationProps(paginatorMeta(query.data));

    return (
        <AppLayout>
            <Helmet>
                <title>{title}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={title}
                    description={description}
                    actions={headerActions}
                />

                {toolbar}

                {query.isError && (
                    <PageBanner
                        tone="destructive"
                        title={t('shift_scheduling.common.error')}
                        action={
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                onClick={() => void query.refetch()}
                            >
                                {t('shift_scheduling.common.retry')}
                            </Button>
                        }
                    />
                )}

                <DataTable<T>
                    columns={columns}
                    data={rows}
                    pagination={pagination}
                    onPageChange={table.setPage}
                    onPageSizeChange={table.onPageSizeChange}
                    onSearchChange={table.onSearchChange}
                    filterValue={table.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={table.resetSearch}
                    isLoading={query.isLoading}
                    searchPlaceholder={t('shift_scheduling.common.search')}
                    entityName={title}
                />

                {!query.isLoading && !query.isError && rows.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t(emptyKey)}
                    </p>
                )}
            </div>

            {dialogs}

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        onCloseDelete();
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {deleting?.title ?? ''}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleting?.description ?? ''}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('shift_scheduling.common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction onClick={onConfirmDelete}>
                            {t('shift_scheduling.common.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}
