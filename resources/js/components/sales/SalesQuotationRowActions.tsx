'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useTranslation } from '@/contexts/i18n-context';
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
    const { t } = useTranslation();
    const tr = (
        key: string,
        fallback: string,
        params?: Record<string, string>,
    ) => {
        const translated = t(key, params);

        return translated === key ? fallback : translated;
    };
    const { can } = usePermissions();
    const { status, quotation_number: quotationNumber } = props.item;
    const number = { number: quotationNumber ?? '' };
    const { run, processing } = useEntityStatusAction<
        SalesQuotation,
        SalesQuotationAction
    >({
        endpoint: '/api/sales-quotations',
        queryKey: 'sales-quotations',
        routeKey: 'ulid',
        successMessages: {
            send: tr('page.sales_quotations.sent', 'Quotation sent.'),
            approve: tr(
                'page.sales_quotations.approved',
                'Quotation approved.',
            ),
            cancel: tr(
                'page.sales_quotations.cancelled',
                'Quotation cancelled.',
            ),
            convert: tr(
                'page.sales_quotations.converted',
                'Sales order created from quotation.',
            ),
        },
        failedMessage: tr(
            'page.sales_quotations.update_failed',
            'Failed to update quotation status.',
        ),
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
            label: tr('page.sales_quotations.action_send', 'Mark as Sent'),
            title: tr(
                'page.sales_quotations.send_title',
                'Mark this quotation as sent?',
            ),
            description: tr(
                'page.sales_quotations.send_description',
                'Quotation :number will be marked as sent to the customer.',
                number,
            ),
            confirmLabel: tr(
                'page.sales_quotations.send_yes',
                'Yes, mark sent',
            ),
        });
    }

    if (can('sales_quotation.approve') && status === 'draft') {
        actions.push({
            action: 'approve',
            label: tr('page.sales_quotations.action_approve', 'Approve'),
            title: tr(
                'page.sales_quotations.approve_title',
                'Approve this quotation?',
            ),
            description: tr(
                'page.sales_quotations.approve_description',
                'Quotation :number will be approved.',
                number,
            ),
            confirmLabel: tr(
                'page.sales_quotations.approve_yes',
                'Yes, approve',
            ),
        });
    }

    if (
        can('sales_quotation.convert') &&
        (status === 'approved' || status === 'sent' || status === 'accepted')
    ) {
        actions.push({
            action: 'convert',
            label: tr(
                'page.sales_quotations.action_convert',
                'Convert to Sales Order',
            ),
            title: tr(
                'page.sales_quotations.convert_title',
                'Convert this quotation to a sales order?',
            ),
            description: tr(
                'page.sales_quotations.convert_description',
                'Quotation :number will be copied into a draft sales order. The quotation can no longer be converted afterwards.',
                number,
            ),
            confirmLabel: tr(
                'page.sales_quotations.convert_yes',
                'Yes, convert',
            ),
        });
    }

    if (
        can('sales_quotation.edit') &&
        (status === 'draft' || status === 'approved' || status === 'sent')
    ) {
        actions.push({
            action: 'cancel',
            label: tr(
                'page.sales_quotations.action_cancel',
                'Cancel Quotation',
            ),
            title: tr(
                'page.sales_quotations.cancel_title',
                'Cancel this quotation?',
            ),
            description: tr(
                'page.sales_quotations.cancel_description',
                'Quotation :number will be cancelled.',
                number,
            ),
            confirmLabel: tr('page.sales_quotations.cancel_yes', 'Yes, cancel'),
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
            processingLabel={tr('common.processing', 'Updating...')}
        />
    );
}
