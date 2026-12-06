'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import {
    taxPeriodFilterFields,
    withoutEmptyTaxPeriod,
} from '@/components/tax/taxPeriodOptions';
import { WithholdingTaxSlipDetailDialog } from '@/components/tax/WithholdingTaxSlipDetailDialog';
import { WithholdingTaxSlipFormDialog } from '@/components/tax/WithholdingTaxSlipFormDialog';
import {
    canDeleteWithholdingTaxSlip,
    canEditWithholdingTaxSlip,
} from '@/components/tax/withholdingTaxSlipStatusRules';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useWithholdingTaxSlipActions } from '@/hooks/useWithholdingTaxSlipActions';
import AppLayout from '@/layouts/app-layout';
import {
    type WithholdingTaxSlip,
    type WithholdingTaxSlipFormData,
} from '@/types/tax';
import {
    createActionsColumn,
    createDateColumn,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { translateOr } from '@/utils/i18nFallback';
import { type ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/withholding-tax-slips';
const QUERY_KEY = ['withholding-tax-slips'];

export default function WithholdingTaxSlipsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('tax_report.create');
    const canEdit = can('tax_report.edit');
    const canDelete = can('tax_report.delete');

    const [detailTarget, setDetailTarget] = useState<WithholdingTaxSlip | null>(
        null,
    );

    const crud = useCrudPage<WithholdingTaxSlip, WithholdingTaxSlipFormData>({
        entityName: 'Withholding Tax Slip',
        toastEntityName: t('page.withholding_tax_slips.title'),
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        loadDetailOnEdit: true,
        initialFilters: { search: '' },
        getDeleteMessage: (slip) =>
            translateOr(
                t,
                'withholding_tax_slips.delete_message',
                `This action cannot be undone. This will permanently delete ${slip.slip_number}.`,
                { number: slip.slip_number },
            ),
    });

    const actions = useWithholdingTaxSlipActions(() => setDetailTarget(null));

    const pageTitle = t('page.withholding_tax_slips.title');
    const description = t('page.withholding_tax_slips.description');

    const columns = useMemo<ColumnDef<WithholdingTaxSlip>[]>(
        () => [
            createTextColumn<WithholdingTaxSlip>({
                accessorKey: 'slip_number',
                label: {
                    key: 'column.slip_number',
                    fallback: 'Slip number',
                },
                primary: true,
                mobile: 'title',
                description: (row) => row.counterparty_name,
            }),
            createTextColumn<WithholdingTaxSlip>({
                accessorKey: 'counterparty_name',
                label: { key: 'column.counterparty', fallback: 'Counterparty' },
                mobile: 'detail',
            }),
            createDateColumn<WithholdingTaxSlip>({
                accessorKey: 'slip_date',
                label: { key: 'column.slip_date', fallback: 'Slip date' },
                mobile: 'detail',
            }),
            createStatusBadgeColumn<WithholdingTaxSlip>({
                accessorKey: 'status',
                label: { key: 'column.status', fallback: 'Status' },
                mobile: 'badge',
            }),
            createActionsColumn<WithholdingTaxSlip>({
                onView: setDetailTarget,
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
                canEdit: canEditWithholdingTaxSlip,
                canDelete: canDeleteWithholdingTaxSlip,
            }),
        ],
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: 'page.withholding_tax_slips.search_placeholder',
            fallback: 'Search withholding tax slips...',
        }),
        ...taxPeriodFilterFields(),
    ];

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/withholding-tax-slips' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader title={pageTitle} description={description} />
                    <DataTable<WithholdingTaxSlip>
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
                            crud.handleFilterChange(withoutEmptyTaxPeriod(next))
                        }
                        onResetFilters={crud.resetFilters}
                        filterFields={filterFields}
                        entityName={pageTitle}
                        exportEndpoint=""
                        onAdd={canCreate ? crud.handleAdd : undefined}
                        onView={setDetailTarget}
                    />
                </div>
            </AppLayout>

            <WithholdingTaxSlipFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            <WithholdingTaxSlipDetailDialog
                open={detailTarget !== null}
                onClose={() => setDetailTarget(null)}
                slip={detailTarget}
                actions={{
                    canEdit,
                    canDelete,
                    onEdit: (slip) => {
                        setDetailTarget(null);
                        crud.handleEdit(slip);
                    },
                    onDelete: (slip) => {
                        setDetailTarget(null);
                        crud.handleDelete(slip);
                    },
                    onIssue: (slip) =>
                        actions.mutate({ ulid: slip.ulid, action: 'issue' }),
                    onVoid: (slip) =>
                        actions.mutate({ ulid: slip.ulid, action: 'void' }),
                }}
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
