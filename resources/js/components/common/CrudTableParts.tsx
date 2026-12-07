'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import type { FieldDescriptor } from '@/components/common/filters';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import type { ColumnDef } from '@tanstack/react-table';

type CrudState<T> = CrudPageState<T, unknown, FilterState>;

interface CrudDataTableProps<T> {
    crud: CrudState<T>;
    columns: ColumnDef<T>[];
    filterFields: FieldDescriptor[];
    entityName: string;
    searchPlaceholder?: string;
    onAdd?: () => void;
}

/** DataTable terhubung ke `useCrudPage` untuk daftar CRUD ringan. */
export function CrudDataTable<T extends object>({
    crud,
    columns,
    filterFields,
    entityName,
    searchPlaceholder,
    onAdd,
}: Readonly<CrudDataTableProps<T>>) {
    return (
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
            onFilterChange={(next) =>
                crud.handleFilterChange(next as Partial<typeof crud.filters>)
            }
            onResetFilters={crud.resetFilters}
            filterFields={filterFields}
            exportEndpoint=""
            searchPlaceholder={searchPlaceholder}
            entityName={entityName}
            onAdd={onAdd}
        />
    );
}

interface CrudDeleteDialogProps<T> {
    crud: CrudState<T>;
    canDelete: boolean;
    title: string;
    getDeleteMessage: (item: T) => string;
}

/** Dialog konfirmasi hapus yang dikunci oleh izin hapus. */
export function CrudDeleteDialog<T extends object>({
    crud,
    canDelete,
    title,
    getDeleteMessage,
}: Readonly<CrudDeleteDialogProps<T>>) {
    return (
        <DeleteConfirmationDialog
            open={crud.itemToDelete !== null && canDelete}
            onOpenChange={(next) => {
                if (!next) crud.handleDeleteCancel();
            }}
            item={crud.itemToDelete}
            onConfirm={crud.handleDeleteConfirm}
            isLoading={crud.isDeleting}
            getDeleteMessage={getDeleteMessage}
            title={title}
        />
    );
}
