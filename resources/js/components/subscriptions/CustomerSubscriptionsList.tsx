'use client';

import {
    CrudDataTable,
    CrudDeleteDialog,
} from '@/components/common/CrudTableParts';
import {
    createAsyncSelectFilterField,
    createBranchFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { useFormDialogState } from '@/hooks/useEntityFormDialog';
import { usePermissions } from '@/hooks/usePermissions';
import type { CustomerSubscription } from '@/types/subscription';
import { useCallback, useMemo, useState } from 'react';
import { BillingRecordsSheet } from './BillingRecordsSheet';
import { ChangePlanDialog } from './ChangePlanDialog';
import {
    createSubscriptionColumns,
    createSubscriptionExtraActionItems,
    type SubscriptionColumnActions,
} from './SubscriptionColumns';
import { SubscriptionFormDialog } from './SubscriptionFormDialog';
import { SubscriptionKpiCards } from './SubscriptionKpiCards';
import { SubscriptionLifecycleDialog } from './SubscriptionLifecycleDialog';
import {
    SUBSCRIPTION_API,
    SUBSCRIPTION_QUERY_KEY,
    SUBSCRIPTION_STATUS_OPTIONS,
    resolveSubscriptionActions,
    type SubscriptionPermissions,
} from './subscription-helpers';
import { useSubscriptionLifecycle } from './useSubscriptionLifecycle';

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.subscriptions.search_placeholder',
                fallback: 'Search subscription number or customer...',
            },
        ),
        createSelectFilterField(
            'status',
            {
                key: 'page.subscriptions.status_label',
                fallback: 'Status',
            },
            SUBSCRIPTION_STATUS_OPTIONS,
            {
                key: 'page.subscriptions.all_statuses',
                fallback: 'All statuses',
            },
        ),
        createAsyncSelectFilterField(
            'plan_id',
            { key: 'page.subscriptions.plan_label', fallback: 'Plan' },
            '/api/subscription-plans',
            { key: 'page.subscriptions.all_plans', fallback: 'All plans' },
        ),
        createBranchFilterField(),
    ];
}

export function CustomerSubscriptionsList() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('subscription.create');
    const canEdit = can('subscription.edit');
    const canDeleteItem = can('subscription.delete');
    const canManageLifecycle = can('subscription.manage_lifecycle');
    const permissions = useMemo<SubscriptionPermissions>(
        () => ({
            canCreate,
            canEdit,
            canDelete: canDeleteItem,
            canManageLifecycle,
        }),
        [canCreate, canEdit, canDeleteItem, canManageLifecycle],
    );

    const crud = useCrudPage<CustomerSubscription, unknown>({
        entityName: 'Subscription',
        apiEndpoint: SUBSCRIPTION_API,
        queryKey: SUBSCRIPTION_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '', plan_id: '', branch_id: '' },
        initialPagination: { page: 1, per_page: 15 },
    });

    const dialog = useFormDialogState<CustomerSubscription>();
    const lifecycle = useSubscriptionLifecycle();
    const [billingFor, setBillingFor] = useState<CustomerSubscription | null>(
        null,
    );
    const [changePlanFor, setChangePlanFor] =
        useState<CustomerSubscription | null>(null);

    const columns = useMemo(() => createSubscriptionColumns(), []);

    const columnActions = useMemo<SubscriptionColumnActions>(
        () => ({
            ...permissions,
            onEdit: dialog.openEdit,
            onDelete: crud.handleDelete,
            onViewBilling: setBillingFor,
            onChangePlan: setChangePlanFor,
            onLifecycle: lifecycle.request,
        }),
        [permissions, dialog.openEdit, crud.handleDelete, lifecycle.request],
    );

    const getExtraActionItems = useCallback(
        (item: CustomerSubscription) =>
            createSubscriptionExtraActionItems(item, columnActions),
        [columnActions],
    );

    // Edit/Delete hanya untuk draft + izin (1:1 desktop & kartu mobile).
    const canEditRow = useCallback(
        (item: CustomerSubscription) =>
            resolveSubscriptionActions(item, permissions).edit,
        [permissions],
    );
    const canDeleteRow = useCallback(
        (item: CustomerSubscription) =>
            resolveSubscriptionActions(item, permissions).delete,
        [permissions],
    );

    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <SubscriptionKpiCards />

            <CrudDataTable<CustomerSubscription>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                searchPlaceholder={t('page.subscriptions.search_placeholder')}
                entityName={t('page.subscriptions.entity_name')}
                onAdd={canCreate ? dialog.openAdd : undefined}
                onEdit={dialog.openEdit}
                onDelete={crud.handleDelete}
                canEdit={canEditRow}
                canDelete={canDeleteRow}
                getExtraActionItems={getExtraActionItems}
            />

            <SubscriptionFormDialog
                open={dialog.open}
                onOpenChange={dialog.onOpenChange}
                entity={dialog.entity}
            />

            <SubscriptionLifecycleDialog lifecycle={lifecycle} />

            <ChangePlanDialog
                subscription={changePlanFor}
                onClose={() => setChangePlanFor(null)}
            />

            <BillingRecordsSheet
                subscription={billingFor}
                onClose={() => setBillingFor(null)}
            />

            <CrudDeleteDialog
                crud={crud}
                canDelete={canDeleteItem}
                title={t('page.subscriptions.delete_title')}
                getDeleteMessage={(item) =>
                    t('page.subscriptions.delete_message', {
                        number: item.subscription_number,
                    })
                }
            />
        </>
    );
}
