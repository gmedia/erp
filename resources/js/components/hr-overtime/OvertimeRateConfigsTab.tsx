'use client';

import {
    createSelectFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo } from 'react';
import { OvertimeDataTable, OvertimeDeleteDialog } from './OvertimeCrudParts';
import { createOvertimeRateConfigColumns } from './OvertimeRateConfigColumns';
import { OvertimeRateConfigFormDialog } from './OvertimeRateConfigFormDialog';
import {
    OVERTIME_DAY_TYPE_OPTIONS,
    type OvertimeRateConfigItem,
} from './hr-overtime-helpers';
import { useFormDialogState } from './useOvertimeFormDialog';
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

    const dialog = useFormDialogState<OvertimeRateConfigItem>();

    const columns = useMemo(
        () =>
            createOvertimeRateConfigColumns({
                onEdit: dialog.openEdit,
                onDelete: crud.handleDelete,
                canEdit,
                canDelete: canDeleteItem,
            }),
        [crud.handleDelete, dialog.openEdit, canEdit, canDeleteItem],
    );

    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <OvertimeDataTable<OvertimeRateConfigItem>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                searchPlaceholder={t(
                    'page.hr_overtime.rate.search_placeholder',
                )}
                entityName={t('page.hr_overtime.rate.entity_name')}
                onAdd={canCreate ? dialog.openAdd : undefined}
            />

            <OvertimeRateConfigFormDialog
                open={dialog.open}
                onOpenChange={dialog.onOpenChange}
                entity={dialog.entity}
            />

            <OvertimeDeleteDialog
                crud={crud}
                canDelete={canDeleteItem}
                title={t('page.hr_overtime.rate.delete_title')}
                getDeleteMessage={(item) =>
                    t('page.hr_overtime.rate.delete_message', {
                        tier: String(item.hour_tier_from),
                    })
                }
            />
        </>
    );
}
