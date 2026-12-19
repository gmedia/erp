'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type SupplierBill } from '@/types/supplier-bill';
import { translateOr } from '@/utils/i18nFallback';

type SupplierBillAction = 'cancel';

export function SupplierBillRowActions(
    props: Readonly<RowActionHandlers<SupplierBill>>,
) {
    const { t } = useTranslation();
    const tr = (
        key: string,
        fallback: string,
        params?: Record<string, string>,
    ) => translateOr(t, key, fallback, params);
    const { can } = usePermissions();
    const { status, bill_number: billNumber } = props.item;
    const { run, processing } = useEntityStatusAction<
        SupplierBill,
        SupplierBillAction
    >({
        endpoint: '/api/supplier-bills',
        routeKey: 'ulid',
        queryKey: 'supplier-bills',
        successMessages: {
            cancel: tr('page.supplier_bills.cancelled', 'Bill cancelled.'),
        },
        failedMessage: tr(
            'page.supplier_bills.cancel_failed',
            'Failed to cancel bill.',
        ),
        request: (_action, id) => ({
            method: 'put',
            url: `/api/supplier-bills/${id}`,
            body: { status: 'cancelled' },
        }),
    });

    const actions: StatusActionConfig<SupplierBillAction>[] = [];
    if (can('supplier_bill.edit') && status === 'confirmed') {
        actions.push({
            action: 'cancel',
            label: tr('page.supplier_bills.action_cancel', 'Cancel Bill'),
            title: tr('page.supplier_bills.cancel_title', 'Cancel this bill?'),
            description: tr(
                'page.supplier_bills.cancel_description',
                'Bill :number will be cancelled and its journal reversed.',
                { number: billNumber ?? '' },
            ),
            confirmLabel: tr('page.supplier_bills.cancel_yes', 'Yes, cancel'),
        });
    }

    return (
        <StatusRowActions
            {...props}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel={tr(
                'page.supplier_bills.cancelling',
                'Cancelling...',
            )}
        />
    );
}
