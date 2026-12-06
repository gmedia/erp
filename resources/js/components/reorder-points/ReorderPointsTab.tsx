'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ReorderPointFormData } from '@/utils/schemas';
import { useMemo } from 'react';
import {
    createReorderPointColumns,
    type WarehouseReorderPoint,
} from './ReorderPointColumns';
import { createReorderPointFilterFields } from './ReorderPointFilters';
import { ReorderPointFormDialog } from './ReorderPointFormDialog';

const API_ENDPOINT = '/api/warehouse-reorder-points';
const DEFAULT_COLUMN_VISIBILITY = {
    branch: false,
    max_qty: false,
    preferred_supplier: false,
};
const QUERY_KEY = ['warehouse-reorder-points'];

export function ReorderPointsTab() {
    const { can } = usePermissions();
    const canCreate = can('warehouse_reorder_point.create');
    const canEdit = can('warehouse_reorder_point.edit');
    const canDelete = can('warehouse_reorder_point.delete');

    const crud = useCrudPage<WarehouseReorderPoint, ReorderPointFormData>({
        entityName: 'Reorder Point',
        apiEndpoint: API_ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', warehouse_id: '', branch_id: '' },
        loadDetailOnEdit: false,
        getDeleteMessage: (item) =>
            `This action cannot be undone. This will permanently delete the reorder point for ${item.product?.name ?? 'this product'}.`,
    });

    const columns = useMemo(
        () =>
            createReorderPointColumns({
                canEdit,
                canDelete,
                onEdit: crud.handleEdit,
                onDelete: crud.handleDelete,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );
    const filterFields = useMemo(() => createReorderPointFilterFields(), []);

    return (
        <>
            <DataTable<WarehouseReorderPoint>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={
                    crud.filters as Record<string, string | number | undefined>
                }
                onFilterChange={(next) =>
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                exportEndpoint=""
                entityName="Reorder Point"
                onAdd={canCreate ? crud.handleAdd : undefined}
            />
            <ReorderPointFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />
            <DeleteConfirmationDialog
                open={Boolean(crud.itemToDelete)}
                onOpenChange={(open) => {
                    if (!open) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
