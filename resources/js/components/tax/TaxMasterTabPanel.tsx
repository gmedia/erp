'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { type CrudPageConfig, useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type TaxGroup, type TaxRule } from '@/types/tax';
import { type ColumnDef } from '@tanstack/react-table';

type TaxMasterItem = TaxGroup | TaxRule;

interface TaxMasterTabPanelProps<T extends TaxMasterItem, FormData> {
    columns: ColumnDef<T>[];
    apiEndpoint: string;
    queryKey: string[];
    entityName: string;
    toastEntityName: string;
    searchPlaceholder: TranslatableLabel;
    FormComponent: React.ComponentType<{
        open: boolean;
        onOpenChange: (open: boolean) => void;
        entity?: T | null;
        onSubmit: (data: FormData) => void;
        isLoading?: boolean;
    }>;
    toolbarActions?: React.ReactNode;
    getDeleteMessage: (item: T) => string;
}

export function TaxMasterTabPanel<T extends TaxMasterItem, FormData>({
    columns,
    apiEndpoint,
    queryKey,
    entityName,
    toastEntityName,
    searchPlaceholder,
    FormComponent,
    toolbarActions,
    getDeleteMessage,
}: Readonly<TaxMasterTabPanelProps<T, FormData>>) {
    const config: CrudPageConfig<T> = {
        entityName,
        toastEntityName,
        apiEndpoint,
        queryKey,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage,
    };

    const crud = useCrudPage<T, FormData>(config);
    const { can } = usePermissions();

    const filterFields: FieldDescriptor[] =
        createSimpleEntityFilterFields(searchPlaceholder);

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
                entityName={entityName}
                exportEndpoint=""
                onAdd={can('tax_master.create') ? crud.handleAdd : undefined}
                onEdit={can('tax_master.edit') ? crud.handleEdit : undefined}
                onDelete={
                    can('tax_master.delete') ? crud.handleDelete : undefined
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
