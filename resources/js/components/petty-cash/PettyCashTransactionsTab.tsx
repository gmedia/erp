'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { pettyCashTransactionColumns } from '@/components/petty-cash/PettyCashTransactionColumns';
import { PettyCashTransactionDetailDialog } from '@/components/petty-cash/PettyCashTransactionDetailDialog';
import { PettyCashTransactionForm } from '@/components/petty-cash/PettyCashTransactionForm';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type PettyCashTransaction,
    type PettyCashTransactionFormData,
} from '@/types/treasury';
import { useMemo, useState } from 'react';

const ENDPOINT = '/api/petty-cash-transactions';
const QUERY_KEY = ['petty-cash-transactions'];

export function PettyCashTransactionsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('petty_cash.create');
    const canEdit = can('petty_cash.edit');
    const canDelete = can('petty_cash.delete');

    const [detailTarget, setDetailTarget] =
        useState<PettyCashTransaction | null>(null);

    const crud = useCrudPage<
        PettyCashTransaction,
        PettyCashTransactionFormData
    >({
        entityName: 'Petty Cash Voucher',
        toastEntityName: t('page.petty_cash.title'),
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '', type: '' },
        getDeleteMessage: (item) =>
            t('page.petty_cash.delete_message', {
                number: item.transaction_number ?? '',
            }),
    });

    const columns = useMemo(
        () =>
            pettyCashTransactionColumns({
                onView: setDetailTarget,
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: 'page.petty_cash.search_placeholder',
            fallback: 'Search transaction number or description...',
        }),
        createSelectFilterField(
            'status',
            { key: 'filter_field.status', fallback: 'Status' },
            [
                {
                    value: 'draft',
                    label: { key: 'status.draft', fallback: 'Draft' },
                },
                {
                    value: 'posted',
                    label: { key: 'status.posted', fallback: 'Posted' },
                },
                {
                    value: 'cancelled',
                    label: { key: 'status.cancelled', fallback: 'Cancelled' },
                },
            ],
            { key: 'filter_field.all_statuses', fallback: 'All Statuses' },
        ),
        createSelectFilterField(
            'type',
            { key: 'page.petty_cash.type', fallback: 'Type' },
            [
                {
                    value: 'opening',
                    label: {
                        key: 'form_fields.petty_cash_transactions.type_opening',
                        fallback: 'Opening balance',
                    },
                },
                {
                    value: 'disbursement',
                    label: {
                        key: 'form_fields.petty_cash_transactions.type_disbursement',
                        fallback: 'Disbursement',
                    },
                },
                {
                    value: 'replenishment',
                    label: {
                        key: 'form_fields.petty_cash_transactions.type_replenishment',
                        fallback: 'Replenishment',
                    },
                },
                {
                    value: 'return',
                    label: {
                        key: 'form_fields.petty_cash_transactions.type_return',
                        fallback: 'Return',
                    },
                },
            ],
            { key: 'filter.all_types', fallback: 'All types' },
        ),
    ];

    return (
        <>
            <DataTable<PettyCashTransaction>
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
                entityName={t('page.petty_cash.title')}
                exportEndpoint=""
                onAdd={canCreate ? crud.handleAdd : undefined}
                onView={setDetailTarget}
                onEdit={canEdit ? crud.handleEdit : undefined}
                onDelete={canDelete ? crud.handleDelete : undefined}
            />

            <PettyCashTransactionForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            {detailTarget !== null && (
                <PettyCashTransactionDetailDialog
                    open
                    onClose={() => setDetailTarget(null)}
                    transaction={detailTarget}
                />
            )}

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
