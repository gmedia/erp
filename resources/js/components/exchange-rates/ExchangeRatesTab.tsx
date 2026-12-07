'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { RATE_TYPE_OPTIONS } from '@/components/fx/fx-helpers';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ExchangeRateFormData } from '@/utils/schemas';
import { useMemo } from 'react';
import {
    createExchangeRateColumns,
    type ExchangeRate,
} from './ExchangeRateColumns';
import { ExchangeRateFormDialog } from './ExchangeRateFormDialog';

const API_ENDPOINT = '/api/exchange-rates';
const QUERY_KEY = ['exchange-rates'];
const DEFAULT_COLUMN_VISIBILITY = { branch: false };

/** Filter kurs: pencarian, jenis kurs, mata uang asal, cabang. */
function createExchangeRateFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'fx.search_placeholder',
                fallback: 'Search currency code...',
            },
        ),
        createSelectFilterField(
            'rate_type',
            { key: 'fx.form.rate_type', fallback: 'Rate Type' },
            [...RATE_TYPE_OPTIONS],
            { key: 'fx.all_rate_types', fallback: 'All rate types' },
        ),
        createTextFilterField(
            'from_currency',
            { key: 'fx.form.from_currency', fallback: 'From Currency' },
            { key: 'fx.form.currency_placeholder', fallback: 'e.g. USD' },
        ),
    ];
}

export function ExchangeRatesTab() {
    const { can } = usePermissions();
    const canCreate = can('exchange_rate.create');
    const canEdit = can('exchange_rate.edit');
    const canDelete = can('exchange_rate.delete');
    const canPickGlobal = can('view_all_branches');

    const crud = useCrudPage<ExchangeRate, ExchangeRateFormData>({
        entityName: 'Exchange Rate',
        apiEndpoint: API_ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            rate_type: '',
            from_currency: '',
        },
        loadDetailOnEdit: false,
    });

    const columns = useMemo(
        () =>
            createExchangeRateColumns({
                canEdit: (item) =>
                    canEdit && (item.branch_id !== null || canPickGlobal),
                canDelete: (item) =>
                    canDelete && (item.branch_id !== null || canPickGlobal),
                onEdit: crud.handleEdit,
                onDelete: crud.handleDelete,
                globalLabel: 'Global',
            }),
        [canEdit, canDelete, canPickGlobal, crud.handleEdit, crud.handleDelete],
    );

    const filterFields = useMemo(() => createExchangeRateFilterFields(), []);

    return (
        <>
            <DataTable<ExchangeRate>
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
                entityName="Exchange Rate"
                onAdd={canCreate ? crud.handleAdd : undefined}
            />
            <ExchangeRateFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
                canPickGlobal={canPickGlobal}
            />
            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) =>
                    `${item.from_currency}/${item.to_currency} (${item.effective_from})`
                }
            />
        </>
    );
}
