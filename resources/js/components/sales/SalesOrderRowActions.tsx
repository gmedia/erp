'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type SalesOrder } from '@/types/sales-order';

type SalesOrderAction =
    | 'confirm'
    | 'confirm_override'
    | 'bill_services'
    | 'cancel';

const CONFIRMABLE_STATUSES = ['draft', 'pending_approval'];

const BILLABLE_STATUSES = [
    'confirmed',
    'partially_delivered',
    'delivered',
    'partially_billed',
];

/**
 * Aksi status pesanan penjualan. Semua URL memakai `ulid` (routeKey), bukan `id` (Rule 10).
 *
 * - Konfirmasi tersedia untuk draft dan pending_approval; `Override Batas Kredit` hanya untuk
 *   pengguna berizin `sales_order.override_credit` (backend tetap memeriksa izin).
 * - Tagih jasa hanya untuk SO mode standar yang sudah dikonfirmasi/terkirim/tertagih sebagian.
 */
export function SalesOrderRowActions(
    props: Readonly<RowActionHandlers<SalesOrder>>,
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
    const {
        status,
        order_number: orderNumber,
        billing_mode: billingMode,
    } = props.item;
    const number = { number: orderNumber ?? '' };

    const { run, processing } = useEntityStatusAction<
        SalesOrder,
        SalesOrderAction
    >({
        endpoint: '/api/sales-orders',
        queryKey: 'sales-orders',
        routeKey: 'ulid',
        successMessages: {
            confirm: tr(
                'page.sales_orders.confirmed',
                'Sales order confirmed.',
            ),
            confirm_override: tr(
                'page.sales_orders.confirmed',
                'Sales order confirmed.',
            ),
            bill_services: tr(
                'page.sales_orders.service_invoice_created',
                'Service invoice created.',
            ),
            cancel: tr('page.sales_orders.cancelled', 'Sales order cancelled.'),
        },
        failedMessage: tr(
            'page.sales_orders.update_failed',
            'Failed to update sales order.',
        ),
        request: (action, ulid) => {
            if (action === 'confirm') {
                return {
                    method: 'post',
                    url: `/api/sales-orders/${ulid}/confirm`,
                };
            }

            if (action === 'confirm_override') {
                return {
                    method: 'post',
                    url: `/api/sales-orders/${ulid}/confirm`,
                    body: { override_credit: true },
                };
            }

            if (action === 'bill_services') {
                return {
                    method: 'post',
                    url: `/api/sales-orders/${ulid}/create-invoice`,
                };
            }

            return {
                method: 'post',
                url: `/api/sales-orders/${ulid}/cancel`,
            };
        },
    });

    const actions: StatusActionConfig<SalesOrderAction>[] = [];

    if (can('sales_order.approve') && CONFIRMABLE_STATUSES.includes(status)) {
        actions.push({
            action: 'confirm',
            label: tr('page.sales_orders.action_confirm', 'Confirm Order'),
            title: tr(
                'page.sales_orders.confirm_title',
                'Confirm this sales order?',
            ),
            description: tr(
                'page.sales_orders.confirm_description',
                'Order :number will be confirmed and stock will be reserved for stockable items.',
                number,
            ),
            confirmLabel: tr('page.sales_orders.confirm_yes', 'Yes, confirm'),
        });
    }

    if (
        can('sales_order.approve') &&
        can('sales_order.override_credit') &&
        CONFIRMABLE_STATUSES.includes(status)
    ) {
        actions.push({
            action: 'confirm_override',
            label: tr(
                'page.sales_orders.action_confirm_override',
                'Confirm (Override Credit Limit)',
            ),
            title: tr(
                'page.sales_orders.confirm_override_title',
                'Confirm and override the credit limit?',
            ),
            description: tr(
                'page.sales_orders.confirm_override_description',
                "Order :number will be confirmed even if it exceeds the customer's credit limit.",
                number,
            ),
            confirmLabel: tr(
                'page.sales_orders.confirm_override_yes',
                'Yes, override',
            ),
        });
    }

    if (
        can('sales_order.edit') &&
        billingMode === 'standard' &&
        BILLABLE_STATUSES.includes(status)
    ) {
        actions.push({
            action: 'bill_services',
            label: tr(
                'page.sales_orders.action_bill_services',
                'Bill Services',
            ),
            title: tr(
                'page.sales_orders.bill_services_title',
                'Create an invoice for service items?',
            ),
            description: tr(
                'page.sales_orders.bill_services_description',
                'Remaining service and non-stock lines of order :number will be invoiced as a draft.',
                number,
            ),
            confirmLabel: tr(
                'page.sales_orders.bill_services_yes',
                'Yes, create invoice',
            ),
        });
    }

    if (
        can('sales_order.edit') &&
        (status === 'draft' || status === 'confirmed')
    ) {
        actions.push({
            action: 'cancel',
            label: tr('page.sales_orders.action_cancel', 'Cancel Order'),
            title: tr(
                'page.sales_orders.cancel_title',
                'Cancel this sales order?',
            ),
            description: tr(
                'page.sales_orders.cancel_description',
                'Order :number will be cancelled and its stock reservations released.',
                number,
            ),
            confirmLabel: tr('page.sales_orders.cancel_yes', 'Yes, cancel'),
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
