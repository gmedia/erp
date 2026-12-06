'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type SalesQuotation } from '@/types/sales-quotation';

type SalesQuotationAction = 'send' | 'approve' | 'cancel' | 'convert';

/**
 * Aksi status penawaran. Semua URL memakai `ulid` (routeKey), bukan `id` (Rule 10).
 */
export function SalesQuotationRowActions(
    props: Readonly<RowActionHandlers<SalesQuotation>>,
) {
    const { can } = usePermissions();
    const { status, quotation_number: quotationNumber } = props.item;
    const { run, processing } = useEntityStatusAction<
        SalesQuotation,
        SalesQuotationAction
    >({
        endpoint: '/api/sales-quotations',
        queryKey: 'sales-quotations',
        routeKey: 'ulid',
        successMessages: {
            send: 'Quotation sent.',
            approve: 'Quotation approved.',
            cancel: 'Quotation cancelled.',
            convert: 'Sales order created from quotation.',
        },
        failedMessage: 'Failed to update quotation status.',
        request: (action, ulid) => {
            if (action === 'approve') {
                return {
                    method: 'post',
                    url: `/api/sales-quotations/${ulid}/approve`,
                };
            }

            if (action === 'convert') {
                return {
                    method: 'post',
                    url: `/api/sales-quotations/${ulid}/convert-to-order`,
                };
            }

            const target = action === 'send' ? 'sent' : 'cancelled';

            return {
                method: 'post',
                url: `/api/sales-quotations/${ulid}/transition`,
                body: { status: target },
            };
        },
    });

    const actions: StatusActionConfig<SalesQuotationAction>[] = [];

    if (
        can('sales_quotation.edit') &&
        (status === 'draft' || status === 'approved')
    ) {
        actions.push({
            action: 'send',
            label: 'Mark as Sent',
            title: 'Mark this quotation as sent?',
            description: `Quotation ${quotationNumber ?? ''} will be marked as sent to the customer.`,
            confirmLabel: 'Yes, mark sent',
        });
    }

    if (can('sales_quotation.approve') && status === 'draft') {
        actions.push({
            action: 'approve',
            label: 'Approve',
            title: 'Approve this quotation?',
            description: `Quotation ${quotationNumber ?? ''} will be approved.`,
            confirmLabel: 'Yes, approve',
        });
    }

    if (
        can('sales_quotation.convert') &&
        (status === 'approved' || status === 'sent' || status === 'accepted')
    ) {
        actions.push({
            action: 'convert',
            label: 'Convert to Sales Order',
            title: 'Convert this quotation to a sales order?',
            description: `Quotation ${quotationNumber ?? ''} will be copied into a draft sales order. The quotation can no longer be converted afterwards.`,
            confirmLabel: 'Yes, convert',
        });
    }

    if (
        can('sales_quotation.edit') &&
        (status === 'draft' || status === 'approved' || status === 'sent')
    ) {
        actions.push({
            action: 'cancel',
            label: 'Cancel Quotation',
            title: 'Cancel this quotation?',
            description: `Quotation ${quotationNumber ?? ''} will be cancelled.`,
            confirmLabel: 'Yes, cancel',
        });
    }

    const isDraft = status === 'draft';

    return (
        <StatusRowActions
            {...props}
            onEdit={isDraft ? props.onEdit : undefined}
            onDelete={isDraft ? props.onDelete : undefined}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel="Updating..."
        />
    );
}
