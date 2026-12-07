'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { type FilterState } from '@/hooks/useCrudFilters';
import { type CrudPageConfig, useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ColumnDef } from '@tanstack/react-table';
import { type ReactNode } from 'react';

export interface CrudTabFormProps<T, FormData> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: T | null;
    onSubmit: (data: FormData) => void;
    isLoading?: boolean;
}

export interface CrudTabPanelProps<T extends object, FormData> {
    columns: ColumnDef<T>[];
    apiEndpoint: string;
    queryKey: string[];
    entityName: string;
    toastEntityName: string;
    /** Prefix izin: `${prefix}.create`, `.edit`, `.delete` menentukan tombol aksi. */
    permissionPrefix: string;
    searchPlaceholder: TranslatableLabel;
    FormComponent: React.ComponentType<CrudTabFormProps<T, FormData>>;
    getDeleteMessage: (item: T) => string;
    toolbarActions?: ReactNode;
    /** Bidang filter kustom; default hanya kotak pencarian. */
    filterFields?: FieldDescriptor[];
    initialFilters?: FilterState;
    /** Konten di atas tabel (mis. kartu ringkasan) yang mengikuti filter aktif. */
    header?: (filters: FilterState) => ReactNode;
    /** Dipanggil setelah create/update/delete sukses. */
    onMutationSuccess?: () => void;
}

/**
 * Tab CRUD generik berbasis `useCrudPage`: tabel server-side (15 baris/halaman),
 * form tambah/ubah, dan konfirmasi hapus. Kunci URL mutasi memakai `ulid`.
 */
export function CrudTabPanel<T extends object, FormData>({
    columns,
    apiEndpoint,
    queryKey,
    entityName,
    toastEntityName,
    permissionPrefix,
    searchPlaceholder,
    FormComponent,
    getDeleteMessage,
    toolbarActions,
    filterFields,
    initialFilters,
    header,
    onMutationSuccess,
}: Readonly<CrudTabPanelProps<T, FormData>>) {
    const config: CrudPageConfig<T> = {
        entityName,
        toastEntityName,
        apiEndpoint,
        queryKey,
        identifierKey: 'ulid',
        initialFilters: initialFilters ?? { search: '' },
        initialPagination: { page: 1, per_page: 15 },
        getDeleteMessage,
        onMutationSuccess,
    };

    const crud = useCrudPage<T, FormData>(config);
    const { can } = usePermissions();

    const fields: FieldDescriptor[] =
        filterFields ?? createSimpleEntityFilterFields(searchPlaceholder);

    return (
        <>
            {header?.(crud.filters)}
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
                filterFields={fields}
                entityName={entityName}
                exportEndpoint=""
                onAdd={
                    can(`${permissionPrefix}.create`)
                        ? crud.handleAdd
                        : undefined
                }
                onEdit={
                    can(`${permissionPrefix}.edit`)
                        ? crud.handleEdit
                        : undefined
                }
                onDelete={
                    can(`${permissionPrefix}.delete`)
                        ? crud.handleDelete
                        : undefined
                }
                extraToolbarActions={toolbarActions}
            />

            <FormComponent
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            <DeleteConfirmationDialog
                open={!!crud.itemToDelete}
                onOpenChange={(open) => !open && crud.handleDeleteCancel()}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
