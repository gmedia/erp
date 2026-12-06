'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type DeliveryOrder } from '@/types/delivery-order';

type DeliveryOrderAction = 'dispatch' | 'deliver' | 'cancel';

/**
 * Aksi status surat jalan. Semua URL memakai `ulid` (routeKey), bukan `id` (Rule 10).
 */
export function DeliveryOrderRowActions(
    props: Readonly<RowActionHandlers<DeliveryOrder>>,
) {
    const { can } = usePermissions();
    const { status, delivery_number: deliveryNumber } = props.item;
    const { run, processing } = useEntityStatusAction<
        DeliveryOrder,
        DeliveryOrderAction
    >({
        endpoint: '/api/delivery-orders',
        queryKey: 'delivery-orders',
        routeKey: 'ulid',
        successMessages: {
            dispatch: 'Delivery order dispatched.',
            deliver: 'Delivery order marked as delivered.',
            cancel: 'Delivery order cancelled.',
        },
        failedMessage: 'Failed to update delivery order status.',
        request: (action, ulid) => ({
            method: 'post',
            url: `/api/delivery-orders/${ulid}/${action}`,
        }),
    });

    const actions: StatusActionConfig<DeliveryOrderAction>[] = [];

    if (can('delivery_order.dispatch') && status === 'draft') {
        actions.push({
            action: 'dispatch',
            label: 'Dispatch',
            title: 'Dispatch this delivery order?',
            description: `Delivery order ${deliveryNumber ?? ''} will be dispatched and stock will be issued.`,
            confirmLabel: 'Yes, dispatch',
        });
    }

    if (can('delivery_order.dispatch') && status === 'dispatched') {
        actions.push({
            action: 'deliver',
            label: 'Mark as Delivered',
            title: 'Mark this delivery order as delivered?',
            description: `Delivery order ${deliveryNumber ?? ''} will be marked as delivered.`,
            confirmLabel: 'Yes, mark delivered',
        });
    }

    const canCancel =
        status === 'draft'
            ? can('delivery_order.edit')
            : status === 'dispatched' && can('delivery_order.dispatch');

    if (canCancel) {
        actions.push({
            action: 'cancel',
            label: 'Cancel',
            title: 'Cancel this delivery order?',
            description: `Delivery order ${deliveryNumber ?? ''} will be cancelled.${status === 'dispatched' ? ' Stock and COGS will be reversed.' : ''}`,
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
