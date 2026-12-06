'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { type RowActionHandlers } from '@/components/common/StatusRowActions';
import { SalesDocumentRowStatusActions } from '@/components/sales/sales-document-shared';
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
            label: 'Confirm',
            title: 'Confirm this sales return?',
            description: `Sales return ${returnNumber ?? ''} will be confirmed. Stock, COGS, and the credit note will be posted.`,
            confirmLabel: 'Yes, confirm',
        });
    }

    if (
        can('sales_return.edit') &&
        (status === 'draft' || status === 'confirmed')
    ) {
        actions.push({
            action: 'cancel',
            label: 'Cancel',
            title: 'Cancel this sales return?',
            description: `Sales return ${returnNumber ?? ''} will be cancelled.${status === 'confirmed' ? ' Stock and COGS will be reversed.' : ''}`,
            confirmLabel: 'Yes, cancel',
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
