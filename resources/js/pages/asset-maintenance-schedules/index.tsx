'use client';

import { assetMaintenanceScheduleColumns } from '@/components/asset-maintenance-schedules/AssetMaintenanceScheduleColumns';
import { AssetMaintenanceScheduleFormDialog } from '@/components/asset-maintenance-schedules/AssetMaintenanceScheduleFormDialog';
import { AssetMaintenanceScheduleViewDialog } from '@/components/asset-maintenance-schedules/AssetMaintenanceScheduleViewDialog';
import {
    DUE_STATES,
    MAINTENANCE_FREQUENCIES,
    MAINTENANCE_SCHEDULES_ENDPOINT,
    MAINTENANCE_SCHEDULES_QUERY_KEY,
    MAINTENANCE_TYPES,
    isScheduleDue,
    type AssetMaintenanceSchedule,
} from '@/components/asset-maintenance-schedules/types';
import { useAssetMaintenanceScheduleMutations } from '@/components/asset-maintenance-schedules/useAssetMaintenanceSchedules';
import { DataTable } from '@/components/common/DataTableCore';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useFinanceList } from '@/components/finance/useFinanceList';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';

const LIST_PARAMS = {
    maintenance_type: 'maintenance_type',
    frequency: 'frequency',
    is_active: 'is_active',
    due_state: 'due_state',
} as const;

const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'maintenance_type',
        { key: 'asset_maintenance_schedule.filter.type', fallback: 'Type' },
        translatedOptions(
            'asset_maintenance_schedule.type.',
            MAINTENANCE_TYPES.map((value) => [value, value] as const),
        ),
        {
            key: 'asset_maintenance_schedule.filter.all_types',
            fallback: 'All types',
        },
    ),
    createSelectFilterField(
        'frequency',
        {
            key: 'asset_maintenance_schedule.filter.frequency',
            fallback: 'Frequency',
        },
        translatedOptions(
            'asset_maintenance_schedule.frequency.',
            MAINTENANCE_FREQUENCIES.map((value) => [value, value] as const),
        ),
        {
            key: 'asset_maintenance_schedule.filter.all_frequencies',
            fallback: 'All frequencies',
        },
    ),
    createSelectFilterField(
        'is_active',
        {
            key: 'asset_maintenance_schedule.filter.status',
            fallback: 'Active status',
        },
        translatedOptions('asset_maintenance_schedule.status.', [
            ['true', 'Active', 'asset_maintenance_schedule.status.active'],
            ['false', 'Inactive', 'asset_maintenance_schedule.status.inactive'],
        ]),
        {
            key: 'asset_maintenance_schedule.filter.all_statuses',
            fallback: 'All statuses',
        },
    ),
    createSelectFilterField(
        'due_state',
        {
            key: 'asset_maintenance_schedule.filter.due_state',
            fallback: 'Due state',
        },
        translatedOptions(
            'asset_maintenance_schedule.due_state.',
            DUE_STATES.map((value) => [value, value] as const),
        ),
        {
            key: 'asset_maintenance_schedule.filter.all_due_states',
            fallback: 'All due states',
        },
    ),
];

export default function AssetMaintenanceSchedulesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<AssetMaintenanceSchedule | null>(
        null,
    );
    const [viewing, setViewing] = useState<AssetMaintenanceSchedule | null>(
        null,
    );
    const [deleting, setDeleting] = useState<AssetMaintenanceSchedule | null>(
        null,
    );

    const { create, update, remove, generate } =
        useAssetMaintenanceScheduleMutations();

    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<AssetMaintenanceSchedule>({
            endpoint: MAINTENANCE_SCHEDULES_ENDPOINT,
            queryKey: MAINTENANCE_SCHEDULES_QUERY_KEY,
            params: LIST_PARAMS,
        });

    const canCreate = can('asset_maintenance_schedule.create');
    const canEdit = can('asset_maintenance_schedule.edit');
    const canDelete = can('asset_maintenance_schedule.delete');

    const handleFormSubmit = async (payload: Record<string, unknown>) => {
        if (editing) {
            await update.mutateAsync({ ulid: editing.ulid, payload });
        } else {
            await create.mutateAsync(payload);
        }
    };

    return (
        <>
            <Helmet>
                <title>{t('asset_maintenance_schedule.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('asset_maintenance_schedule.title'),
                        href: '/asset-maintenance-schedules',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('asset_maintenance_schedule.title')}
                        description={t(
                            'asset_maintenance_schedule.page_description',
                        )}
                    />
                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('asset_maintenance_schedule.load_error')}
                        />
                    ) : null}
                    <DataTable<AssetMaintenanceSchedule>
                        columns={assetMaintenanceScheduleColumns}
                        data={rows}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={filters}
                        onFilterChange={applyFilters}
                        onResetFilters={reset}
                        filterFields={FILTER_FIELDS}
                        searchPlaceholder={t(
                            'asset_maintenance_schedule.search_placeholder',
                        )}
                        onAdd={
                            canCreate
                                ? () => {
                                      setEditing(null);
                                      setFormOpen(true);
                                  }
                                : undefined
                        }
                        onEdit={
                            canEdit
                                ? (schedule) => {
                                      setEditing(schedule);
                                      setFormOpen(true);
                                  }
                                : undefined
                        }
                        onDelete={
                            canDelete
                                ? (schedule) => setDeleting(schedule)
                                : undefined
                        }
                        emptyState={t('asset_maintenance_schedule.empty')}
                        getExtraActionItems={(schedule) => [
                            <DropdownMenuItem
                                key="view"
                                onClick={() => setViewing(schedule)}
                            >
                                {t('asset_maintenance_schedule.action.view')}
                            </DropdownMenuItem>,
                            ...(canEdit && isScheduleDue(schedule)
                                ? [
                                      <DropdownMenuItem
                                          key="generate"
                                          disabled={generate.isPending}
                                          onClick={() =>
                                              generate.mutate(schedule.ulid)
                                          }
                                      >
                                          {t(
                                              'asset_maintenance_schedule.action.generate',
                                          )}
                                      </DropdownMenuItem>,
                                  ]
                                : []),
                        ]}
                    />
                </div>
            </AppLayout>

            {formOpen ? (
                <AssetMaintenanceScheduleFormDialog
                    key={editing?.ulid ?? 'new'}
                    schedule={editing}
                    isSaving={create.isPending || update.isPending}
                    onClose={() => {
                        setFormOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={handleFormSubmit}
                />
            ) : null}

            {viewing ? (
                <AssetMaintenanceScheduleViewDialog
                    schedule={viewing}
                    canEdit={canEdit}
                    isGenerating={generate.isPending}
                    onClose={() => setViewing(null)}
                    onEdit={() => {
                        setEditing(viewing);
                        setViewing(null);
                        setFormOpen(true);
                    }}
                    onGenerate={() => {
                        generate.mutate(viewing.ulid, {
                            onSuccess: () => setViewing(null),
                        });
                    }}
                />
            ) : null}

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('asset_maintenance_schedule.delete.title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                'asset_maintenance_schedule.delete.description',
                            ).replace('{title}', deleting?.title ?? '')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('asset_maintenance_schedule.action.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                if (!deleting) return;
                                remove.mutate(deleting.ulid, {
                                    onSettled: () => setDeleting(null),
                                });
                            }}
                        >
                            {t(
                                'asset_maintenance_schedule.action.confirm_delete',
                            )}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
