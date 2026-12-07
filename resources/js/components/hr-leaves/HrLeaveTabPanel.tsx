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
import { type ComponentType, type ReactNode, useMemo } from 'react';

export interface HrLeaveFormProps<E, FormData> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: E | null;
    onSubmit: (data: FormData) => void;
    isLoading?: boolean;
}

interface RowAccess<R> {
    canEdit: boolean;
    canDelete: boolean;
    onView?: (row: R) => void;
    onEdit: (row: R) => void;
    onDelete: (row: R) => void;
}

interface HrLeaveTabPanelProps<
    E extends { ulid: string },
    R extends E,
    FormData,
> {
    columns: (access: RowAccess<R>) => ColumnDef<R>[];
    mapRow: (item: E) => R;
    apiEndpoint: string;
    queryKey: string[];
    entityName: string;
    searchPlaceholder: TranslatableLabel;
    filterFields?: FieldDescriptor[];
    /** Filter awal (mis. bulan aktif); default hanya `search` kosong. */
    initialFilters?: FilterState;
    /** Tanpa FormComponent, tab bersifat baca-saja (tidak ada tombol Tambah/dialog form). */
    FormComponent?: ComponentType<HrLeaveFormProps<E, FormData>>;
    createPermission?: string;
    editPermission?: string;
    deletePermission?: string;
    getDeleteMessage?: (item: E) => string;
    onView?: (row: R) => void;
    toolbarActions?: ReactNode;
}

export function HrLeaveTabPanel<
    E extends { ulid: string },
    R extends E,
    FormData,
>({
    columns,
    mapRow,
    apiEndpoint,
    queryKey,
    entityName,
    searchPlaceholder,
    filterFields,
    initialFilters,
    FormComponent,
    createPermission,
    editPermission,
    deletePermission,
    getDeleteMessage,
    onView,
    toolbarActions,
}: Readonly<HrLeaveTabPanelProps<E, R, FormData>>) {
    const config: CrudPageConfig<E> = {
        entityName,
        toastEntityName: entityName,
        apiEndpoint,
        queryKey,
        identifierKey: 'ulid',
        loadDetailOnEdit: true,
        initialFilters: initialFilters ?? { search: '' },
        initialPagination: { page: 1, per_page: 15 },
        getDeleteMessage,
    };

    const crud = useCrudPage<E, FormData>(config);
    const { can } = usePermissions();
    const canEdit = editPermission !== undefined && can(editPermission);
    const canDelete = deletePermission !== undefined && can(deletePermission);
    const canCreate =
        FormComponent !== undefined &&
        createPermission !== undefined &&
        can(createPermission);

    const rows = useMemo(() => crud.data.map(mapRow), [crud.data, mapRow]);
    const { handleEdit, handleDelete } = crud;
    const tableColumns = useMemo(
        () =>
            columns({
                canEdit,
                canDelete,
                onView,
                onEdit: handleEdit,
                onDelete: handleDelete,
            }),
        [columns, canEdit, canDelete, onView, handleEdit, handleDelete],
    );
    const fields =
        filterFields ?? createSimpleEntityFilterFields(searchPlaceholder);

    return (
        <>
            <DataTable<R>
                columns={tableColumns}
                data={rows}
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
                onView={onView}
                onAdd={canCreate ? crud.handleAdd : undefined}
                extraToolbarActions={toolbarActions}
            />

            {FormComponent ? (
                <FormComponent
                    open={crud.isFormOpen}
                    onOpenChange={crud.handleFormClose}
                    entity={crud.selectedItem}
                    onSubmit={crud.handleFormSubmit}
                    isLoading={crud.isCreating || crud.isUpdating}
                />
            ) : null}

            {canDelete ? (
                <DeleteConfirmationDialog
                    open={!!crud.itemToDelete}
                    onOpenChange={(open) => !open && crud.handleDeleteCancel()}
                    item={crud.itemToDelete}
                    onConfirm={crud.handleDeleteConfirm}
                    isLoading={crud.isDeleting}
                    getDeleteMessage={crud.getDeleteMessage}
                />
            ) : null}
        </>
    );
}
