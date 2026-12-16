'use client';

import { useListTable } from '@/components/common/list-table';
import {
    manufacturingActiveColumn,
    manufacturingIdentityColumn,
    manufacturingNameColumn,
    manufacturingNumericColumn,
} from '@/components/manufacturing/manufacturing-columns';
import { ManufacturingActiveFilter } from '@/components/manufacturing/manufacturing-ui';
import { ManufacturingCrudDataTable } from '@/components/manufacturing/ManufacturingCrudDataTable';
import { ManufacturingCrudDialogs } from '@/components/manufacturing/ManufacturingCrudDialogs';
import { ManufacturingBranchFilter } from '@/components/manufacturing/ManufacturingFilterBar';
import { ManufacturingPageShell } from '@/components/manufacturing/ManufacturingPageShell';
import { useManufacturingCrudPage } from '@/components/manufacturing/useManufacturingCrudPage';
import { WorkCenterFormDialog } from '@/components/manufacturing/WorkCenterFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import type { WorkCenter } from '@/types/manufacturing-advanced';
import { createActionsColumn } from '@/utils/columns';
import { formatNumber, formatPercent } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';

export default function WorkCentersPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const table = useListTable(15);

    const [branchId, setBranchId] = useState('');
    const [activeFilter, setActiveFilter] = useState('');

    const crud = useManufacturingCrudPage<WorkCenter>({
        resource: 'work-centers',
        queryKey: ['work-centers'],
        table,
        filters: { branch_id: branchId, is_active: activeFilter },
        savedMessage: t('page.work_centers.saved'),
        deletedMessage: t('page.work_centers.deleted'),
    });
    const { openCreate, openEdit, setDeleting } = crud;

    const columns = useMemo<ColumnDef<WorkCenter>[]>(
        () => [
            manufacturingIdentityColumn<WorkCenter>(
                'code',
                t('page.work_centers.code'),
            ),
            manufacturingNameColumn<WorkCenter>(
                t('page.work_centers.name'),
                'max-w-64',
            ),
            {
                id: 'branch',
                header: t('page.work_centers.branch'),
                meta: {
                    headerLabel: t('page.work_centers.branch'),
                    mobile: 'detail',
                    mobileLabel: t('page.work_centers.branch'),
                },
                cell: ({ row }) => (
                    <div className="max-w-48 truncate">
                        {row.original.branch?.name ??
                            t('page.work_centers.branch_company_wide')}
                    </div>
                ),
            },
            manufacturingNumericColumn<WorkCenter>(
                'capacity_hours_per_day',
                t('page.work_centers.capacity_hours_per_day'),
                (record) => formatNumber(record.capacity_hours_per_day),
            ),
            manufacturingNumericColumn<WorkCenter>(
                'efficiency_pct',
                t('page.work_centers.efficiency_pct'),
                (record) =>
                    formatPercent(record.efficiency_pct, {
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    }),
            ),
            manufacturingNumericColumn<WorkCenter>(
                'working_days_per_week',
                t('page.work_centers.working_days_per_week'),
                (record) => record.working_days_per_week,
            ),
            manufacturingActiveColumn<WorkCenter>(
                t('page.work_centers.is_active'),
            ),
            createActionsColumn<WorkCenter>({
                onEdit: openEdit,
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('work_center.edit'),
                canDelete: () => can('work_center.delete'),
            }),
        ],
        [can, openEdit, setDeleting, t],
    );

    return (
        <ManufacturingPageShell
            title={t('page.work_centers.title')}
            description={t('page.work_centers.description')}
            addLabel={t('page.work_centers.add')}
            onAdd={openCreate}
            canCreate={can('work_center.create')}
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                <div className="w-full sm:w-64">
                    <ManufacturingBranchFilter
                        value={branchId}
                        onChange={(value) => {
                            setBranchId(value);
                            table.setPage(1);
                        }}
                    />
                </div>
                <ManufacturingActiveFilter
                    value={activeFilter}
                    onChange={(value) => {
                        setActiveFilter(value);
                        table.setPage(1);
                    }}
                    ariaLabel={t('page.work_centers.is_active')}
                />
            </div>

            <ManufacturingCrudDataTable<WorkCenter>
                crud={crud}
                columns={columns}
                entityName={t('page.work_centers.title')}
                errorTitle={t('page.work_centers.load_error')}
                searchPlaceholder={t('page.work_centers.search_placeholder')}
                permissionPrefix="work_center"
                hideAdd
                onResetFilters={() => {
                    table.resetSearch();
                    setBranchId('');
                    setActiveFilter('');
                }}
            />

            <ManufacturingCrudDialogs
                crud={crud}
                deleteTitle={t('page.work_centers.delete_title')}
                deleteDescription={(record) =>
                    t('page.work_centers.delete_confirm', {
                        code: record.code,
                    })
                }
                renderForm={(props) => <WorkCenterFormDialog {...props} />}
            />
        </ManufacturingPageShell>
    );
}
