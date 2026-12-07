'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import type { CustomerSubscription } from '@/types/subscription';
import { createDateColumn } from '@/utils/columns';
import { createMetaColumn } from '@/utils/meta-column';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { SubscriptionStatusBadge } from './SubscriptionBadges';
import {
    resolveSubscriptionActions,
    type SubscriptionPermissions,
} from './subscription-helpers';

export type SubscriptionLifecycleAction =
    | 'activate'
    | 'pause'
    | 'resume'
    | 'cancel';

export type SubscriptionColumnActions = SubscriptionPermissions & {
    onEdit: (item: CustomerSubscription) => void;
    onDelete: (item: CustomerSubscription) => void;
    onViewBilling: (item: CustomerSubscription) => void;
    onChangePlan: (item: CustomerSubscription) => void;
    onLifecycle: (
        action: SubscriptionLifecycleAction,
        item: CustomerSubscription,
    ) => void;
};

const LIFECYCLE_ITEMS: SubscriptionLifecycleAction[] = [
    'activate',
    'pause',
    'resume',
    'cancel',
];

export function createSubscriptionColumns(
    actions: SubscriptionColumnActions,
): ColumnDef<CustomerSubscription>[] {
    return [
        createMetaColumn<CustomerSubscription>({
            id: 'subscription_number',
            accessor: 'subscription_number',
            label: {
                key: 'page.subscriptions.number',
                fallback: 'Subscription No.',
            },
            mobile: 'title',
            cell: ({ row }) => (
                <span className="font-medium text-foreground">
                    {row.original.subscription_number}
                </span>
            ),
        }),
        createMetaColumn<CustomerSubscription>({
            id: 'customer',
            accessor: (row) => row.customer?.name ?? '',
            label: {
                key: 'page.subscriptions.customer',
                fallback: 'Customer',
            },
            mobile: 'subtitle',
            cell: ({ row }) => row.original.customer?.name ?? '-',
        }),
        createMetaColumn<CustomerSubscription>({
            id: 'plan',
            accessor: (row) => row.plan?.name ?? '',
            label: { key: 'page.subscriptions.plan_label', fallback: 'Plan' },
            mobile: 'detail',
            cell: ({ row }) => row.original.plan?.name ?? '-',
        }),
        createMetaColumn<CustomerSubscription>({
            id: 'branch',
            accessor: (row) => row.branch?.name ?? '',
            label: { key: 'column.branch', fallback: 'Branch' },
            mobile: 'detail',
            cell: ({ row }) => row.original.branch?.name ?? '-',
        }),
        createMetaColumn<CustomerSubscription>({
            id: 'quantity',
            accessor: 'quantity',
            label: { key: 'page.subscriptions.quantity', fallback: 'Quantity' },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {formatNumberByRegionalSettings(row.original.quantity)}
                </span>
            ),
        }),
        createDateColumn<CustomerSubscription>({
            accessorKey: 'start_date',
            label: {
                key: 'page.subscriptions.start_date',
                fallback: 'Start Date',
            },
            mobile: 'detail',
        }),
        createDateColumn<CustomerSubscription>({
            accessorKey: 'next_billing_date',
            label: {
                key: 'page.subscriptions.next_billing_date',
                fallback: 'Next Billing',
            },
            mobile: 'detail',
        }),
        createMetaColumn<CustomerSubscription>({
            id: 'status',
            accessor: 'status',
            label: {
                key: 'page.subscriptions.status_label',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <SubscriptionStatusBadge status={row.original.status} />
            ),
        }),
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <SubscriptionRowActions item={row.original} actions={actions} />
            ),
        },
    ];
}

function SubscriptionRowActions({
    item,
    actions,
}: Readonly<{
    item: CustomerSubscription;
    actions: SubscriptionColumnActions;
}>) {
    const allowed = resolveSubscriptionActions(item, actions);
    const extraItems = [
        <DropdownMenuItem
            key="billing"
            onSelect={() => actions.onViewBilling(item)}
        >
            <LabelText
                label={{
                    key: 'page.subscriptions.action.billing_records',
                    fallback: 'Billing Records',
                }}
            />
        </DropdownMenuItem>,
        ...LIFECYCLE_ITEMS.filter((action) => allowed[action]).map((action) => (
            <DropdownMenuItem
                key={action}
                onSelect={() => actions.onLifecycle(action, item)}
            >
                <LabelText
                    label={{
                        key: `page.subscriptions.action.${action}`,
                        fallback: action,
                    }}
                />
            </DropdownMenuItem>
        )),
        ...(allowed.changePlan
            ? [
                  <DropdownMenuItem
                      key="change_plan"
                      onSelect={() => actions.onChangePlan(item)}
                  >
                      <LabelText
                          label={{
                              key: 'page.subscriptions.action.change_plan',
                              fallback: 'Change Plan',
                          }}
                      />
                  </DropdownMenuItem>,
              ]
            : []),
    ];

    return (
        <GenericActions
            item={item}
            onEdit={allowed.edit ? actions.onEdit : undefined}
            onDelete={allowed.delete ? actions.onDelete : undefined}
            extraItems={extraItems}
        />
    );
}
