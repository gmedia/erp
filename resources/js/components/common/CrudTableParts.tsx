'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import type { FieldDescriptor } from '@/components/common/filters';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

type CrudState<T> = CrudPageState<T, unknown, FilterState>;

interface CrudDataTableProps<T> {
    crud: CrudState<T>;
    columns: ColumnDef<T>[];
    filterFields: FieldDescriptor[];
    entityName: string;
    searchPlaceholder?: string;
    onAdd?: () => void;
    /** Aksi baris: diteruskan ke DataTable agar menu desktop & kartu mobile identik. */
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    canEdit?: (item: T) => boolean;
    canDelete?: (item: T) => boolean;
    getExtraActionItems?: (item: T) => ReactNode[];
}

/** DataTable terhubung ke `useCrudPage` untuk daftar CRUD ringan. */
export function CrudDataTable<T extends object>({
    crud,
    columns,
    filterFields,
    entityName,
    searchPlaceholder,
    onAdd,
    onEdit,
    onDelete,
    canEdit,
    canDelete,
    getExtraActionItems,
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
            onEdit={onEdit}
            onDelete={onDelete}
            canEdit={canEdit}
            canDelete={canDelete}
            getExtraActionItems={getExtraActionItems}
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
