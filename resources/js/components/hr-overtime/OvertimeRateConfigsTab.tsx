'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import { createOvertimeRateConfigColumns } from './OvertimeRateConfigColumns';
import { OvertimeRateConfigFormDialog } from './OvertimeRateConfigFormDialog';
import {
    OVERTIME_DAY_TYPE_OPTIONS,
    type OvertimeRateConfigItem,
} from './hr-overtime-helpers';
import {
    OVERTIME_RATE_API_ENDPOINT,
    OVERTIME_RATE_QUERY_KEY,
} from './useOvertimeRateConfigs';

function createFilterFields(): FieldDescriptor[] {
    return [
        createSelectFilterField(
            'day_type',
            { key: 'page.hr_overtime.column.day_type', fallback: 'Day Type' },
            [...OVERTIME_DAY_TYPE_OPTIONS],
            {
                key: 'page.hr_overtime.all_day_types',
                fallback: 'All day types',
            },
        ),
    ];
}

export function OvertimeRateConfigsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('hr_overtime.create');
    const canEdit = can('hr_overtime.edit');
    const canDeleteItem = can('hr_overtime.delete');

    const crud = useCrudPage<OvertimeRateConfigItem, unknown>({
        entityName: 'Overtime Rate Config',
        apiEndpoint: OVERTIME_RATE_API_ENDPOINT,
        queryKey: OVERTIME_RATE_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', day_type: '' },
        initialPagination: { page: 1, per_page: 15 },
    });

    const [formOpen, setFormOpen] = useState(false);
    const [formEntity, setFormEntity] = useState<OvertimeRateConfigItem | null>(
        null,
    );

    const columns = useMemo(
        () =>
            createOvertimeRateConfigColumns({
                onEdit: (item) => {
                    setFormEntity(item);
                    setFormOpen(true);
                },
                onDelete: crud.handleDelete,
                canEdit,
                canDelete: canDeleteItem,
            }),
        [crud.handleDelete, canEdit, canDeleteItem],
    );

    const filterFields = useMemo(() => createFilterFields(), []);

    const openAdd = () => {
        setFormEntity(null);
        setFormOpen(true);
    };

    return (
        <>
            <DataTable<OvertimeRateConfigItem>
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
                searchPlaceholder={t(
                    'page.hr_overtime.rate.search_placeholder',
                )}
                entityName={t('page.hr_overtime.rate.entity_name')}
                onAdd={canCreate ? openAdd : undefined}
            />

            <OvertimeRateConfigFormDialog
                open={formOpen}
                onOpenChange={(next) => {
                    setFormOpen(next);
                    if (!next) setFormEntity(null);
                }}
                entity={formEntity}
            />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && canDeleteItem}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) =>
                    t('page.hr_overtime.rate.delete_message', {
                        tier: String(item.hour_tier_from),
                    })
                }
                title={t('page.hr_overtime.rate.delete_title')}
            />
        </>
    );
}
