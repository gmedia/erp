'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createBranchFilterField,
    createDateRangeFilterFields,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import {
    OVERTIME_STATUS_OPTIONS,
    type OvertimePermissions,
    type OvertimeRequestItem,
} from './hr-overtime-helpers';
import { OvertimeRejectDialog } from './OvertimeRejectDialog';
import { createOvertimeRequestColumns } from './OvertimeRequestColumns';
import { OvertimeRequestDetailDialog } from './OvertimeRequestDetailDialog';
import { OvertimeRequestFormDialog } from './OvertimeRequestFormDialog';
import { OvertimeStatusActionDialog } from './OvertimeStatusActionDialog';
import {
    OVERTIME_API_ENDPOINT,
    OVERTIME_QUERY_KEY,
    useOvertimeWorkflow,
} from './useOvertimeWorkflow';

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.hr_overtime.search_placeholder',
                fallback: 'Search request number...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'page.hr_overtime.column.status', fallback: 'Status' },
            [...OVERTIME_STATUS_OPTIONS],
            { key: 'page.hr_overtime.all_statuses', fallback: 'All statuses' },
        ),
        createBranchFilterField(),
        ...createDateRangeFilterFields(
            { key: 'page.hr_overtime.date_from', fallback: 'From date' },
            { key: 'page.hr_overtime.date_to', fallback: 'To date' },
        ),
    ];
}

export function OvertimeRequestsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('hr_overtime.create');
    const canEdit = can('hr_overtime.edit');
    const canDeleteItem = can('hr_overtime.delete');
    const canApprove = can('hr_overtime.approve');
    const permissions = useMemo<OvertimePermissions>(
        () => ({
            canCreate,
            canEdit,
            canDelete: canDeleteItem,
            canApprove,
        }),
        [canCreate, canEdit, canDeleteItem, canApprove],
    );

    const crud = useCrudPage<OvertimeRequestItem, unknown>({
        entityName: 'Overtime Request',
        apiEndpoint: OVERTIME_API_ENDPOINT,
        queryKey: OVERTIME_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            status: '',
            branch_id: '',
            start_date: '',
            end_date: '',
        },
        initialPagination: { page: 1, per_page: 15 },
    });

    const workflow = useOvertimeWorkflow();
    const [formOpen, setFormOpen] = useState(false);
    const [formEntity, setFormEntity] = useState<OvertimeRequestItem | null>(
        null,
    );
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    // Diturunkan dari data terbaru agar status di modal tidak basi setelah aksi workflow.
    const detailItem = useMemo(
        () =>
            detailUlid === null
                ? null
                : (crud.data.find((row) => row.ulid === detailUlid) ?? null),
        [crud.data, detailUlid],
    );
    const [rejectItem, setRejectItem] = useState<OvertimeRequestItem | null>(
        null,
    );

    const columns = useMemo(
        () =>
            createOvertimeRequestColumns({
                ...permissions,
                onView: (item) => setDetailUlid(item.ulid),
                onEdit: (item) => {
                    setFormEntity(item);
                    setFormOpen(true);
                },
                onDelete: crud.handleDelete,
                onAction: workflow.request,
                onReject: setRejectItem,
            }),
        [crud.handleDelete, workflow.request, permissions],
    );

    const filterFields = useMemo(() => createFilterFields(), []);

    const openAdd = () => {
        setFormEntity(null);
        setFormOpen(true);
    };

    return (
        <>
            <DataTable<OvertimeRequestItem>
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
                exportEndpoint=""
                entityName={t('page.hr_overtime.entity_name')}
                onAdd={canCreate ? openAdd : undefined}
            />

            <OvertimeRequestFormDialog
                open={formOpen}
                onOpenChange={(next) => {
                    setFormOpen(next);
                    if (!next) setFormEntity(null);
                }}
                entity={formEntity}
            />

            <OvertimeRequestDetailDialog
                item={detailItem}
                workflow={workflow}
                permissions={permissions}
                onClose={() => setDetailUlid(null)}
                onReject={(item) => {
                    setDetailUlid(null);
                    setRejectItem(item);
                }}
            />

            <OvertimeRejectDialog
                item={rejectItem}
                onClose={() => setRejectItem(null)}
            />

            <OvertimeStatusActionDialog
                workflow={workflow}
                onConfirmed={() => setDetailUlid(null)}
            />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && canDeleteItem}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) => item.request_number}
                title={t('page.hr_overtime.delete_title')}
            />
        </>
    );
}
