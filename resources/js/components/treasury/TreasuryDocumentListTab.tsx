'use client';

import { type ColumnDef } from '@tanstack/react-table';
import { type ReactNode, useMemo, useState } from 'react';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';

interface TreasuryFormRenderProps<P> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (payload: P) => void;
    isLoading: boolean;
}

interface TreasuryDocumentListTabProps<
    T extends { id: number; ulid: string; status: string },
    P,
> {
    /** `true` = daftar milik karyawan login (ESS): hanya Tambah dan Lihat. */
    viaEss: boolean;
    endpoint: string;
    queryKey: string[];
    /** Nama modul untuk toast dan kolom pencarian, mis. "Uang Muka Karyawan". */
    title: string;
    i18nPrefix: string;
    statuses: readonly string[];
    buildColumns: (handlers: {
        onEdit?: (item: T) => void;
        onDelete?: (item: T) => void;
    }) => ColumnDef<T>[];
    numberOf: (item: T) => string;
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    renderForm: (
        props: TreasuryFormRenderProps<P> & { entity: T | null },
    ) => ReactNode;
    renderDetail: (item: T, onClose: () => void) => ReactNode;
    /** Dokumen yang dibuka otomatis dari tautan notifikasi (`/{modul}/{ulid}`). */
    deepLinkItem?: T | null;
    onDeepLinkClose?: () => void;
}

/**
 * Daftar dokumen Treasury (uang muka & klaim beban): tabel `useCrudPage` (15 baris/halaman, kunci ULID),
 * filter, formulir Tambah/Ubah, dialog detail, dan konfirmasi hapus. Satu implementasi untuk kedua modul
 * dan untuk jalur ESS agar tidak ada blok duplikat.
 */
export function TreasuryDocumentListTab<
    T extends { id: number; ulid: string; status: string },
    P,
>({
    viaEss,
    endpoint,
    queryKey,
    title,
    i18nPrefix,
    statuses,
    buildColumns,
    numberOf,
    canCreate,
    canEdit,
    canDelete,
    renderForm,
    renderDetail,
    deepLinkItem = null,
    onDeepLinkClose,
}: Readonly<TreasuryDocumentListTabProps<T, P>>) {
    const { t } = useTranslation();
    const [detailTarget, setDetailTarget] = useState<T | null>(null);
    const detail = detailTarget ?? deepLinkItem;

    const crud = useCrudPage<T, P>({
        entityName: title,
        toastEntityName: title,
        apiEndpoint: endpoint,
        queryKey,
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '' },
        getDeleteMessage: (item) =>
            t(`${i18nPrefix}.delete_message`, { number: numberOf(item) }),
    });

    const handleEdit = !viaEss && canEdit ? crud.handleEdit : undefined;
    const handleDelete = !viaEss && canDelete ? crud.handleDelete : undefined;

    const columns = useMemo(
        () => buildColumns({ onEdit: handleEdit, onDelete: handleDelete }),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [handleEdit, handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: `${i18nPrefix}.search_placeholder`,
            fallback: 'Search...',
        }),
        createSelectFilterField(
            'status',
            { key: 'filter_field.status', fallback: 'Status' },
            statuses.map((value) => ({
                value,
                label: { key: `status.${value}`, fallback: value },
            })),
            { key: 'filter_field.all_statuses', fallback: 'All Statuses' },
        ),
    ];

    const closeDetail = () => {
        setDetailTarget(null);
        onDeepLinkClose?.();
    };

    return (
        <>
            <DataTable<T>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={crud.handleFilterChange}
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                entityName={title}
                exportEndpoint=""
                onAdd={canCreate ? crud.handleAdd : undefined}
                onView={setDetailTarget}
                onEdit={handleEdit}
                onDelete={handleDelete}
            />

            {renderForm({
                open: crud.isFormOpen,
                onOpenChange: crud.handleFormClose,
                entity: crud.selectedItem,
                onSubmit: crud.handleFormSubmit,
                isLoading: crud.isCreating || crud.isUpdating,
            })}

            {detail !== null && renderDetail(detail, closeDetail)}

            <TreasuryCrudDeleteDialog
                itemToDelete={crud.itemToDelete}
                handleDeleteConfirm={crud.handleDeleteConfirm}
                handleDeleteCancel={crud.handleDeleteCancel}
                isDeleting={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
