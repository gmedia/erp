'use client';

import {
    CrudDataTable,
    CrudDeleteDialog,
} from '@/components/common/CrudTableParts';
import {
    createBinaryStatusFilterField,
    createSelectFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { useFormDialogState } from '@/hooks/useEntityFormDialog';
import { usePermissions } from '@/hooks/usePermissions';
import type { SubscriptionPlan } from '@/types/subscription';
import { useMemo } from 'react';
import { createSubscriptionPlanColumns } from './SubscriptionPlanColumns';
import { SubscriptionPlanFormDialog } from './SubscriptionPlanFormDialog';
import {
    BILLING_INTERVAL_OPTIONS,
    SUBSCRIPTION_PLAN_API,
    SUBSCRIPTION_PLAN_QUERY_KEY,
} from './subscription-helpers';

function createFilterFields(): FieldDescriptor[] {
    return [
        createSelectFilterField(
            'billing_cycle',
            {
                key: 'page.subscriptions.plan.billing_interval',
                fallback: 'Billing Interval',
            },
            BILLING_INTERVAL_OPTIONS,
            {
                key: 'page.subscriptions.plan.all_intervals',
                fallback: 'All intervals',
            },
        ),
        createBinaryStatusFilterField(
            'is_active',
            { key: 'page.subscriptions.plan.is_active', fallback: 'Active' },
            '1',
            '0',
        ),
    ];
}

export function SubscriptionPlansTable() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('subscription_plan.create');
    const canEdit = can('subscription_plan.edit');
    const canDeleteItem = can('subscription_plan.delete');

    const crud = useCrudPage<SubscriptionPlan, unknown>({
        entityName: 'Subscription Plan',
        apiEndpoint: SUBSCRIPTION_PLAN_API,
        queryKey: SUBSCRIPTION_PLAN_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', billing_cycle: '', is_active: '' },
        initialPagination: { page: 1, per_page: 15 },
    });

    const dialog = useFormDialogState<SubscriptionPlan>();

    const columns = useMemo(
        () =>
            createSubscriptionPlanColumns({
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
            <CrudDataTable<SubscriptionPlan>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                searchPlaceholder={t(
                    'page.subscriptions.plan.search_placeholder',
                )}
                entityName={t('page.subscriptions.plan.entity_name')}
                onAdd={canCreate ? dialog.openAdd : undefined}
            />

            <SubscriptionPlanFormDialog
                open={dialog.open}
                onOpenChange={dialog.onOpenChange}
                entity={dialog.entity}
            />

            <CrudDeleteDialog
                crud={crud}
                canDelete={canDeleteItem}
                title={t('page.subscriptions.plan.delete_title')}
                getDeleteMessage={(item) =>
                    t('page.subscriptions.plan.delete_message', {
                        name: item.name,
                    })
                }
            />
        </>
    );
}
