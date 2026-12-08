'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createBranchFilterField,
    createDateFilterFields,
    createEmployeeLookupFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useCallback, useMemo, useState } from 'react';
import {
    resolveTimesheetActions,
    type TimesheetPermissions,
} from './timesheet-actions';
import { useTimesheetWorkflow } from './timesheet-api';
import {
    TIMESHEET_STATUS_OPTIONS,
    timesheetEndpoint,
    timesheetQueryKey,
    type TimesheetItem,
    type TimesheetScope,
} from './timesheet-types';
import {
    createTimesheetColumns,
    createTimesheetWorkflowItems,
} from './TimesheetColumns';
import { TimesheetDetailDialog } from './TimesheetDetailDialog';
import { TimesheetFormDialog } from './TimesheetFormDialog';
import { TimesheetRejectDialog } from './TimesheetRejectDialog';

type ConfirmAction = 'submit' | 'approve';

/** Cabang tersedia lewat filter dan menu Kolom; disembunyikan agar kolom Status tidak terpotong. */
const DEFAULT_COLUMN_VISIBILITY = { branch: false };

function createFilterFields(scope: TimesheetScope): FieldDescriptor[] {
    const status = createSelectFilterField(
        'status',
        { key: 'page.project_timesheets.column.status', fallback: 'Status' },
        [...TIMESHEET_STATUS_OPTIONS],
        {
            key: 'page.project_timesheets.all_statuses',
            fallback: 'All statuses',
        },
    );

    if (scope === 'ess') return [status];

    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.project_timesheets.search_placeholder',
                fallback: 'Search timesheet number or employee...',
            },
        ),
        status,
        createEmployeeLookupFilterField(),
        createBranchFilterField(),
        ...createDateFilterFields([
            {
                name: 'week_start_date',
                label: {
                    key: 'page.project_timesheets.filter.week',
                    fallback: 'Week start (Monday)',
                },
                placeholder: {
                    key: 'page.project_timesheets.filter.week',
                    fallback: 'Week start (Monday)',
                },
            },
        ]),
    ];
}

/** Daftar + form + workflow timesheet; dipakai halaman admin dan tab ESS (`scope`). */
export function TimesheetsPanel({
    scope,
}: Readonly<{ scope: TimesheetScope }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { user, employee } = useAuth();
    const isAdmin = scope === 'admin';

    const permissions = useMemo<TimesheetPermissions>(
        () =>
            isAdmin
                ? {
                      canCreate: can('project_timesheet.create'),
                      canEdit: can('project_timesheet.edit'),
                      canDelete: can('project_timesheet.delete'),
                      canApprove: can('project_timesheet.approve'),
                  }
                : {
                      canCreate: can('ess'),
                      canEdit: can('ess'),
                      canDelete: can('ess'),
                      canApprove: false,
                  },
        [isAdmin, can],
    );
    const viewer = useMemo(
        () => ({ userId: user?.id ?? null, employeeId: employee?.id ?? null }),
        [user, employee],
    );

    const crud = useCrudPage<TimesheetItem, unknown>({
        entityName: 'Timesheet',
        toastEntityName: t('page.project_timesheets.entity_name'),
        apiEndpoint: timesheetEndpoint(scope),
        queryKey: timesheetQueryKey(scope),
        identifierKey: 'ulid',
        loadDetailOnEdit: true,
        initialFilters: isAdmin
            ? {
                  search: '',
                  status: '',
                  employee_id: '',
                  branch_id: '',
                  week_start_date: '',
              }
            : { search: '', status: '' },
        initialPagination: { page: 1, per_page: 15 },
    });
    const workflow = useTimesheetWorkflow(scope);

    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [rejectItem, setRejectItem] = useState<TimesheetItem | null>(null);
    const [confirm, setConfirm] = useState<{
        action: ConfirmAction;
        item: TimesheetItem;
    } | null>(null);

    // Diturunkan dari data terbaru agar status di modal tidak basi setelah aksi workflow.
    const detailItem = useMemo(
        () =>
            detailUlid === null
                ? null
                : (crud.data.find((row) => row.ulid === detailUlid) ?? null),
        [crud.data, detailUlid],
    );

    const columns = useMemo(() => createTimesheetColumns({ scope }), [scope]);
    const handleView = useCallback(
        (item: TimesheetItem) => setDetailUlid(item.ulid),
        [],
    );
    const canEditRow = useCallback(
        (item: TimesheetItem) =>
            resolveTimesheetActions(item, permissions, viewer).edit,
        [permissions, viewer],
    );
    const canDeleteRow = useCallback(
        (item: TimesheetItem) =>
            resolveTimesheetActions(item, permissions, viewer).delete,
        [permissions, viewer],
    );
    const getExtraActionItems = useCallback(
        (item: TimesheetItem) =>
            createTimesheetWorkflowItems(
                item,
                resolveTimesheetActions(item, permissions, viewer),
                {
                    onSubmit: (row) =>
                        setConfirm({ action: 'submit', item: row }),
                    onApprove: (row) =>
                        setConfirm({ action: 'approve', item: row }),
                    onReject: setRejectItem,
                },
                t,
            ),
        [permissions, viewer, t],
    );
    const filterFields = useMemo(() => createFilterFields(scope), [scope]);

    const confirmConfig: StatusActionConfig<ConfirmAction> | undefined = confirm
        ? {
              action: confirm.action,
              label: t(`page.project_timesheets.action.${confirm.action}`),
              title: t(
                  `page.project_timesheets.confirm.${confirm.action}_title`,
              ),
              description: t(
                  `page.project_timesheets.confirm.${confirm.action}_description`,
                  { number: confirm.item.timesheet_number },
              ),
              confirmLabel: t(
                  `page.project_timesheets.action.${confirm.action}`,
              ),
          }
        : undefined;

    const runConfirmed = async () => {
        if (!confirm) return;
        const ok = await workflow.run(confirm.action, confirm.item);
        if (ok) {
            setConfirm(null);
            setDetailUlid(null);
        }
    };

    return (
        <>
            <DataTable<TimesheetItem>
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
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                exportEndpoint=""
                entityName={t('page.project_timesheets.entity_name')}
                searchPlaceholder={t(
                    isAdmin
                        ? 'page.project_timesheets.search_placeholder'
                        : 'page.project_timesheets.ess_search_placeholder',
                )}
                onAdd={permissions.canCreate ? crud.handleAdd : undefined}
                onView={handleView}
                onEdit={crud.handleEdit}
                onDelete={crud.handleDelete}
                canEdit={canEditRow}
                canDelete={canDeleteRow}
                getExtraActionItems={getExtraActionItems}
            />

            <TimesheetFormDialog
                scope={scope}
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
            />

            <TimesheetDetailDialog
                item={detailItem}
                allowed={
                    detailItem
                        ? resolveTimesheetActions(
                              detailItem,
                              permissions,
                              viewer,
                          )
                        : null
                }
                onClose={() => setDetailUlid(null)}
                onSubmit={(item) => setConfirm({ action: 'submit', item })}
                onApprove={(item) => setConfirm({ action: 'approve', item })}
                onReject={(item) => {
                    setDetailUlid(null);
                    setRejectItem(item);
                }}
            />

            <TimesheetRejectDialog
                scope={scope}
                item={rejectItem}
                onClose={() => setRejectItem(null)}
            />

            <StatusActionDialog
                config={confirmConfig}
                processing={workflow.busy}
                processingLabel={t('common.saving')}
                onConfirm={() => void runConfirmed()}
                onCancel={() => setConfirm(null)}
            />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && permissions.canDelete}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) => item.timesheet_number}
                title={t('page.project_timesheets.delete_title')}
            />
        </>
    );
}
