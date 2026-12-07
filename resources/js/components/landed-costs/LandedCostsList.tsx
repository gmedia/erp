'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    LANDED_COST_API,
    LANDED_COST_QUERY_KEY,
} from '@/components/landed-costs/landed-cost-helpers';
import { createLandedCostColumns } from '@/components/landed-costs/LandedCostColumns';
import { LandedCostDetailDialog } from '@/components/landed-costs/LandedCostDetailDialog';
import { createLandedCostFilterFields } from '@/components/landed-costs/LandedCostFilters';
import { LandedCostFormDialog } from '@/components/landed-costs/LandedCostFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type LandedCost, type LandedCostPayload } from '@/types/landed-cost';
import { translateOr } from '@/utils/i18nFallback';
import { useMemo, useState } from 'react';

const DEFAULT_COLUMN_VISIBILITY = {
    allocation_method: false,
};

type LandedCostListFilters = {
    search: string;
    status: string;
    allocation_method: string;
    branch_id: string;
    goods_receipt_id: string;
    start_date: string;
    end_date: string;
};

export function LandedCostsList({
    initialGoodsReceiptId = '',
}: Readonly<{ initialGoodsReceiptId?: string }>) {
    const { can } = usePermissions();
    const { t } = useTranslation();
    const canView = can('landed_cost');
    const canCreate = can('landed_cost.create');
    const canEdit = can('landed_cost.edit');
    const canDelete = can('landed_cost.delete');
    const canPost = can('landed_cost.post');

    const crud = useCrudPage<LandedCost, Partial<LandedCostPayload>>({
        entityName: 'Landed Cost',
        apiEndpoint: LANDED_COST_API,
        queryKey: LANDED_COST_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            status: '',
            allocation_method: '',
            branch_id: '',
            goods_receipt_id: initialGoodsReceiptId,
            start_date: '',
            end_date: '',
        } satisfies LandedCostListFilters,
        loadDetailOnEdit: true,
        getDeleteMessage: (item) =>
            translateOr(
                t,
                'page.landed_costs.delete_message',
                `This action cannot be undone. The draft landed cost ${item.landed_cost_number} will be permanently deleted.`,
                { number: item.landed_cost_number },
            ),
    });

    const [viewItem, setViewItem] = useState<LandedCost | null>(null);

    const columns = useMemo(
        () =>
            createLandedCostColumns({
                canView,
                canEdit,
                canDelete,
                canPost,
                onView: setViewItem,
                onEdit: crud.handleEdit,
                onDelete: crud.handleDelete,
                onPosted: () => setViewItem(null),
            }),
        [
            canView,
            canEdit,
            canDelete,
            canPost,
            crud.handleEdit,
            crud.handleDelete,
        ],
    );
    const filterFields = useMemo(() => createLandedCostFilterFields(), []);

    return (
        <>
            <DataTable<LandedCost>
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
                entityName="Landed Cost"
                onAdd={canCreate ? crud.handleAdd : undefined}
            />
            <LandedCostFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                defaultGoodsReceiptId={initialGoodsReceiptId}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />
            <LandedCostDetailDialog
                open={viewItem !== null}
                onClose={() => setViewItem(null)}
                item={viewItem}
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
