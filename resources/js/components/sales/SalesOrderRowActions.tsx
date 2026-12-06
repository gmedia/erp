'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type SalesOrder } from '@/types/sales-order';

type SalesOrderAction = 'confirm' | 'bill_services' | 'cancel';

/**
 * Aksi status pesanan penjualan. Semua URL memakai `ulid` (routeKey), bukan `id` (Rule 10).
 *
 * - Konfirmasi: `override_credit` hanya dikirim bila pengguna memegang `sales_order.override_credit`.
 * - Tagih jasa: hanya untuk SO mode standar yang sudah dikonfirmasi (backend tetap memvalidasi sisa).
 */
export function SalesOrderRowActions(
    props: Readonly<RowActionHandlers<SalesOrder>>,
) {
    const { can } = usePermissions();
    const {
        status,
        order_number: orderNumber,
        billing_mode: billingMode,
    } = props.item;
    const { run, processing } = useEntityStatusAction<
        SalesOrder,
        SalesOrderAction
    >({
        endpoint: '/api/sales-orders',
        queryKey: 'sales-orders',
        routeKey: 'ulid',
        successMessages: {
            confirm: 'Sales order confirmed.',
            bill_services: 'Service invoice created.',
            cancel: 'Sales order cancelled.',
        },
        failedMessage: 'Failed to update sales order.',
        request: (action, ulid) => {
            if (action === 'confirm') {
                return {
                    method: 'post',
                    url: `/api/sales-orders/${ulid}/confirm`,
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

    if (can('sales_order.approve') && status === 'draft') {
        actions.push({
            action: 'confirm',
            label: 'Confirm Order',
            title: 'Confirm this sales order?',
            description: `Order ${orderNumber ?? ''} will be confirmed and stock will be reserved for stockable items.`,
            confirmLabel: 'Yes, confirm',
        });
    }

    if (
        can('sales_order.edit') &&
        billingMode === 'standard' &&
        status === 'confirmed'
    ) {
        actions.push({
            action: 'bill_services',
            label: 'Bill Services',
            title: 'Create an invoice for service items?',
            description: `Remaining service and non-stock lines of order ${orderNumber ?? ''} will be invoiced as a draft.`,
            confirmLabel: 'Yes, create invoice',
        });
    }

    if (
        can('sales_order.edit') &&
        (status === 'draft' || status === 'confirmed')
    ) {
        actions.push({
            action: 'cancel',
            label: 'Cancel Order',
            title: 'Cancel this sales order?',
            description: `Order ${orderNumber ?? ''} will be cancelled and its stock reservations released.`,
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
