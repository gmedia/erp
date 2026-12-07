'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { pettyCashFundColumns } from '@/components/petty-cash/PettyCashFundColumns';
import { PettyCashFundForm } from '@/components/petty-cash/PettyCashFundForm';
import { PettyCashReplenishmentDialog } from '@/components/petty-cash/PettyCashReplenishmentDialog';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type PettyCashFund,
    type PettyCashFundFormData,
} from '@/types/treasury';
import { useMemo, useState } from 'react';

const ENDPOINT = '/api/petty-cash-funds';
const QUERY_KEY = ['petty-cash-funds'];

export function PettyCashFundsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('petty_cash.create');
    const canEdit = can('petty_cash.edit');
    const canDelete = can('petty_cash.delete');

    const [summaryTarget, setSummaryTarget] = useState<PettyCashFund | null>(
        null,
    );

    const crud = useCrudPage<PettyCashFund, PettyCashFundFormData>({
        entityName: 'Petty Cash Fund',
        toastEntityName: t('page.petty_cash.title'),
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (fund) =>
            t('page.petty_cash.delete_fund_message', { name: fund.name }),
    });

    const columns = useMemo(
        () =>
            pettyCashFundColumns({
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
                onSummary: setSummaryTarget,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = createSimpleEntityFilterFields({
        key: 'page.petty_cash.search_fund_placeholder',
        fallback: 'Search fund code or name...',
    });

    return (
        <>
            <DataTable<PettyCashFund>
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
                entityName={t('page.petty_cash.tab_funds')}
                exportEndpoint=""
                onAdd={canCreate ? crud.handleAdd : undefined}
                onEdit={canEdit ? crud.handleEdit : undefined}
                onDelete={canDelete ? crud.handleDelete : undefined}
            />

            <PettyCashFundForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            <PettyCashReplenishmentDialog
                open={summaryTarget !== null}
                onClose={() => setSummaryTarget(null)}
                fund={summaryTarget}
            />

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
