'use client';

import { CrudDataTable } from '@/components/common/CrudTableParts';
import {
    createBranchFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import type { SubscriptionBillingRecord } from '@/types/subscription';
import { useQueryClient } from '@tanstack/react-query';
import { Play } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import {
    createBillingRunColumns,
    createBillingRunExtraActionItems,
} from './BillingRunColumns';
import {
    BILLING_RECORD_STATUS_OPTIONS,
    SUBSCRIPTION_BILLING_RECORD_API,
    SUBSCRIPTION_BILLING_RECORD_QUERY_NAME,
    SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY,
} from './subscription-helpers';
import { SubscriptionMrrKpiCards } from './SubscriptionMrrKpiCards';
import { SubscriptionRunBillingDialog } from './SubscriptionRunBillingDialog';
import { useBillingRecordRetry } from './useBillingRecordRetry';

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.subscriptions.runs.search_placeholder',
                fallback: 'Search subscription, customer, or invoice number...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'page.subscriptions.runs.col.status', fallback: 'Status' },
            BILLING_RECORD_STATUS_OPTIONS,
            {
                key: 'page.subscriptions.runs.all_statuses',
                fallback: 'All statuses',
            },
        ),
        createBranchFilterField(),
    ];
}

/** Analitik MRR, tombol penagihan manual, dan riwayat catatan penagihan (filter status + retry). */
export function BillingRunsList() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canRunBilling = can('subscription.run_billing');
    const [runOpen, setRunOpen] = useState(false);

    const crud = useCrudPage<SubscriptionBillingRecord, unknown>({
        entityName: 'Billing Record',
        apiEndpoint: SUBSCRIPTION_BILLING_RECORD_API,
        queryKey: [SUBSCRIPTION_BILLING_RECORD_QUERY_NAME],
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '', branch_id: '' },
        initialPagination: { page: 1, per_page: 15 },
    });

    const retry = useBillingRecordRetry(() => {
        void queryClient.invalidateQueries({
            queryKey: SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY,
        });
    });

    const columns = useMemo(() => createBillingRunColumns(), []);
    const getExtraActionItems = useCallback(
        (record: SubscriptionBillingRecord) =>
            createBillingRunExtraActionItems(record, {
                canRetry: canRunBilling,
                onRetry: retry.request,
            }),
        [canRunBilling, retry.request],
    );
    const filterFields = useMemo(() => createFilterFields(), []);
    const branchFilter = String(crud.filters.branch_id ?? '');

    return (
        <>
            <div className="flex items-center justify-end">
                {canRunBilling ? (
                    <Button type="button" onClick={() => setRunOpen(true)}>
                        <Play className="size-4" />
                        {t('page.subscriptions.runs.action.run')}
                    </Button>
                ) : null}
            </div>

            <SubscriptionMrrKpiCards branchId={branchFilter || undefined} />

            <CrudDataTable<SubscriptionBillingRecord>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                searchPlaceholder={t(
                    'page.subscriptions.runs.search_placeholder',
                )}
                entityName={t('page.subscriptions.runs.entity_name')}
                getExtraActionItems={getExtraActionItems}
            />

            <SubscriptionRunBillingDialog
                open={runOpen}
                onOpenChange={setRunOpen}
            />

            <StatusActionDialog
                config={retry.config}
                processing={retry.processing}
                processingLabel={t('common.saving')}
                onConfirm={() => void retry.confirm()}
                onCancel={retry.clear}
            />
        </>
    );
}
