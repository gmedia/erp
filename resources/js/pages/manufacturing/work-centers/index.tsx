'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingDeleteDialog } from '@/components/manufacturing/ManufacturingDeleteDialog';
import { ManufacturingBranchFilter } from '@/components/manufacturing/ManufacturingFilterBar';
import { WorkCenterFormDialog } from '@/components/manufacturing/WorkCenterFormDialog';
import {
    ManufacturingErrorAlert,
    ManufacturingSelectFilter,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    ManufacturingPaginatedResponse,
    WorkCenter,
} from '@/types/manufacturing-advanced';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

export default function WorkCentersPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(15);

    const [branchId, setBranchId] = useState('');
    const [activeFilter, setActiveFilter] = useState('');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<WorkCenter | null>(null);
    const [deleting, setDeleting] = useState<WorkCenter | null>(null);

    const query = useQuery({
        queryKey: [
            'work-centers',
            table.page,
            table.perPage,
            table.search,
            branchId,
            activeFilter,
        ],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<WorkCenter>
            >('/api/work-centers', {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    search: table.search === '' ? undefined : table.search,
                    branch_id: branchId === '' ? undefined : branchId,
                    is_active: activeFilter === '' ? undefined : activeFilter,
                },
            });

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['work-centers'] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post('/api/work-centers', payload);
            } else {
                await axios.put(`/api/work-centers/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t('page.work_centers.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: WorkCenter) => {
            await axios.delete(`/api/work-centers/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.work_centers.deleted'));
            setDeleting(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<WorkCenter>[]>(
        () => [
            {
                accessorKey: 'code',
                header: t('page.work_centers.code'),
                meta: {
                    headerLabel: t('page.work_centers.code'),
                    identity: true,
                },
                cell: ({ row }) => (
                    <div className="font-medium text-foreground">
                        {row.original.code}
                    </div>
                ),
            },
            {
                accessorKey: 'name',
                header: t('page.work_centers.name'),
                meta: { headerLabel: t('page.work_centers.name') },
                cell: ({ row }) => (
                    <div
                        className="max-w-64 truncate"
                        title={row.original.name}
                    >
                        {row.original.name}
                    </div>
                ),
            },
            {
                id: 'branch',
                header: t('page.work_centers.branch'),
                meta: { headerLabel: t('page.work_centers.branch') },
                cell: ({ row }) => (
                    <div className="max-w-48 truncate">
                        {row.original.branch?.name ??
                            t('page.work_centers.branch_company_wide')}
                    </div>
                ),
            },
            {
                accessorKey: 'capacity_hours_per_day',
                header: t('page.work_centers.capacity_hours_per_day'),
                meta: {
                    headerLabel: t('page.work_centers.capacity_hours_per_day'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.capacity_hours_per_day}
                    </div>
                ),
            },
            {
                accessorKey: 'efficiency_pct',
                header: t('page.work_centers.efficiency_pct'),
                meta: {
                    headerLabel: t('page.work_centers.efficiency_pct'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.efficiency_pct}%
                    </div>
                ),
            },
            {
                accessorKey: 'working_days_per_week',
                header: t('page.work_centers.working_days_per_week'),
                meta: {
                    headerLabel: t('page.work_centers.working_days_per_week'),
                    numeric: true,
                },
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.working_days_per_week}
                    </div>
                ),
            },
            {
                id: 'is_active',
                header: t('page.work_centers.is_active'),
                meta: { headerLabel: t('page.work_centers.is_active') },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge
                        status={row.original.is_active ? 'active' : 'inactive'}
                    />
                ),
            },
            createActionsColumn<WorkCenter>({
                onEdit: (record) => {
                    setEditing(record);
                    setDialogOpen(true);
                },
                onDelete: (record) => setDeleting(record),
                canEdit: () => can('work_center.edit'),
                canDelete: () => can('work_center.delete'),
            }),
        ],
        [can, t],
    );

    const openCreate = () => {
        setEditing(null);
        setDialogOpen(true);
    };

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.work_centers.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.work_centers.title')}
                    description={t('page.work_centers.description')}
                    actions={
                        <Button
                            onClick={openCreate}
                            disabled={!can('work_center.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('page.work_centers.add')}
                        </Button>
                    }
                />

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
                    <ManufacturingSelectFilter
                        value={activeFilter}
                        onChange={(value) => {
                            setActiveFilter(value);
                            table.setPage(1);
                        }}
                        ariaLabel={t('page.work_centers.is_active')}
                        options={[
                            { value: '1', label: t('common.active') },
                            { value: '0', label: t('common.inactive') },
                        ]}
                    />
                </div>

                {query.isError ? (
                    <ManufacturingErrorAlert
                        error={query.error}
                        onRetry={() => void query.refetch()}
                        title={t('page.work_centers.load_error')}
                    />
                ) : null}

                <ManufacturingDataTable<WorkCenter>
                    columns={columns}
                    data={query.data?.data ?? []}
                    meta={query.data?.meta}
                    table={table}
                    isLoading={query.isLoading}
                    entityName={t('page.work_centers.title')}
                    onAdd={can('work_center.create') ? openCreate : undefined}
                    onEdit={
                        can('work_center.edit')
                            ? (record) => {
                                  setEditing(record);
                                  setDialogOpen(true);
                              }
                            : undefined
                    }
                    onDelete={
                        can('work_center.delete')
                            ? (record) => setDeleting(record)
                            : undefined
                    }
                    searchPlaceholder={t(
                        'page.work_centers.search_placeholder',
                    )}
                    onResetFilters={() => {
                        table.resetSearch();
                        setBranchId('');
                        setActiveFilter('');
                    }}
                />
            </div>

            {dialogOpen ? (
                <WorkCenterFormDialog
                    record={editing}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            ) : null}

            <ManufacturingDeleteDialog
                open={deleting !== null}
                title={t('page.work_centers.delete_title')}
                description={t('page.work_centers.delete_confirm', {
                    code: deleting?.code ?? '',
                })}
                isDeleting={deleteMutation.isPending}
                onClose={() => setDeleting(null)}
                onConfirm={() => {
                    if (deleting !== null) {
                        deleteMutation.mutate(deleting);
                    }
                }}
            />
        </AppLayout>
    );
}
