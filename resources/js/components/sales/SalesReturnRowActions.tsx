'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { type RowActionHandlers } from '@/components/common/StatusRowActions';
import {
    SalesDocumentRowStatusActions,
    useFallbackTranslator,
} from '@/components/sales/sales-document-shared';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type SalesReturn } from '@/types/sales-return';

type SalesReturnAction = 'confirm' | 'cancel';

/**
 * Aksi status retur penjualan. Semua URL memakai `ulid` (routeKey), bukan `id` (Rule 10).
 * Edit & hapus hanya untuk draft; confirm/cancel mengikuti izin `sales_return.*`.
 */
export function SalesReturnRowActions(
    props: Readonly<RowActionHandlers<SalesReturn>>,
) {
    const { can } = usePermissions();
    const tr = useFallbackTranslator();
    const { status, return_number: returnNumber } = props.item;
    const { run, processing } = useEntityStatusAction<
        SalesReturn,
        SalesReturnAction
    >({
        endpoint: '/api/sales-returns',
        queryKey: 'sales-returns',
        routeKey: 'ulid',
        successMessages: {
            confirm: 'Sales return confirmed.',
            cancel: 'Sales return cancelled.',
        },
        failedMessage: 'Failed to update sales return status.',
        request: (action, ulid) => ({
            method: 'post',
            url: `/api/sales-returns/${ulid}/${action}`,
        }),
    });

    const actions: StatusActionConfig<SalesReturnAction>[] = [];

    if (can('sales_return.confirm') && status === 'draft') {
        actions.push({
            action: 'confirm',
            label: tr('page.sales_returns.action_confirm', 'Confirm'),
            title: tr(
                'page.sales_returns.confirm_title',
                'Confirm this sales return?',
            ),
            description: tr(
                'page.sales_returns.confirm_description',
                `Sales return ${returnNumber ?? ''} will be confirmed. Stock, COGS, and the credit note will be posted.`,
                { number: returnNumber ?? '' },
            ),
            confirmLabel: tr('page.sales_returns.confirm_yes', 'Yes, confirm'),
        });
    }

    const canCancel =
        status === 'draft'
            ? can('sales_return.edit')
            : status === 'confirmed' && can('sales_return.confirm');

    if (canCancel) {
        actions.push({
            action: 'cancel',
            label: tr('page.sales_returns.action_cancel', 'Cancel'),
            title: tr(
                'page.sales_returns.cancel_title',
                'Cancel this sales return?',
            ),
            description:
                status === 'confirmed'
                    ? tr(
                          'page.sales_returns.cancel_description_reversal',
                          `Sales return ${returnNumber ?? ''} will be cancelled. Stock and COGS will be reversed.`,
                          { number: returnNumber ?? '' },
                      )
                    : tr(
                          'page.sales_returns.cancel_description',
                          `Sales return ${returnNumber ?? ''} will be cancelled.`,
                          { number: returnNumber ?? '' },
                      ),
            confirmLabel: tr('page.sales_returns.cancel_yes', 'Yes, cancel'),
        });
    }

    return (
        <SalesDocumentRowStatusActions
            props={props}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel="Updating..."
        />
    );
}
