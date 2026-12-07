'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import type { SubscriptionPlan } from '@/types/subscription';
import { createMetaColumn } from '@/utils/meta-column';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { ActiveBadge } from './SubscriptionBadges';

export type SubscriptionPlanColumnActions = {
    onEdit: (item: SubscriptionPlan) => void;
    onDelete: (item: SubscriptionPlan) => void;
    canEdit: boolean;
    canDelete: boolean;
};

function intervalLabel(plan: SubscriptionPlan) {
    return (
        <span className="whitespace-nowrap">
            {plan.billing_interval_count > 1
                ? `${plan.billing_interval_count} × `
                : null}
            <LabelText
                label={{
                    key: `page.subscriptions.interval.${plan.billing_interval}`,
                    fallback: plan.billing_interval,
                }}
            />
        </span>
    );
}

export function createSubscriptionPlanColumns(
    actions: SubscriptionPlanColumnActions,
): ColumnDef<SubscriptionPlan>[] {
    return [
        createMetaColumn<SubscriptionPlan>({
            id: 'name',
            accessor: 'name',
            label: { key: 'page.subscriptions.plan.name', fallback: 'Name' },
            mobile: 'title',
            cell: ({ row }) => (
                <div className="min-w-0">
                    <div className="truncate font-medium text-foreground">
                        {row.original.name}
                    </div>
                    <div className="truncate text-xs text-muted-foreground">
                        {row.original.code ?? '-'}
                    </div>
                </div>
            ),
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'product',
            accessor: (row) => row.product?.name ?? '',
            label: {
                key: 'page.subscriptions.plan.product',
                fallback: 'Product',
            },
            mobile: 'subtitle',
            cell: ({ row }) => row.original.product?.name ?? '-',
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'billing_interval',
            accessor: 'billing_interval',
            label: {
                key: 'page.subscriptions.plan.billing_interval',
                fallback: 'Billing Interval',
            },
            mobile: 'detail',
            cell: ({ row }) => intervalLabel(row.original),
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'price',
            accessor: 'price',
            label: { key: 'page.subscriptions.plan.price', fallback: 'Price' },
            mobile: 'amount',
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatCurrencyByRegionalSettings(row.original.price, {
                        currency: row.original.currency?.code,
                    })}
                </span>
            ),
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'trial_days',
            accessor: 'trial_days',
            label: {
                key: 'page.subscriptions.plan.trial_days',
                fallback: 'Trial Days',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="tabular-nums">{row.original.trial_days}</span>
            ),
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'customer_subscriptions_count',
            accessor: 'customer_subscriptions_count',
            label: {
                key: 'page.subscriptions.plan.subscriptions_count',
                fallback: 'Subscriptions',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {row.original.customer_subscriptions_count ?? 0}
                </span>
            ),
        }),
        createMetaColumn<SubscriptionPlan>({
            id: 'is_active',
            accessor: 'is_active',
            label: {
                key: 'page.subscriptions.plan.is_active',
                fallback: 'Active',
            },
            mobile: 'badge',
            cell: ({ row }) => <ActiveBadge active={row.original.is_active} />,
        }),
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) =>
                actions.canEdit || actions.canDelete ? (
                    <GenericActions
                        item={row.original}
                        onEdit={actions.canEdit ? actions.onEdit : undefined}
                        onDelete={
                            actions.canDelete ? actions.onDelete : undefined
                        }
                    />
                ) : null,
        },
    ];
}
