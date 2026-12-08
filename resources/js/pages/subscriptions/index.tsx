'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { CustomerSubscriptionsList } from '@/components/subscriptions/CustomerSubscriptionsList';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Subscriptions', titleKey: 'menu.subscriptions', href: '#' },
    {
        title: 'Customer Subscriptions',
        titleKey: 'menu.customer_subscriptions',
        href: '/subscriptions',
    },
];

export default function CustomerSubscriptionsPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Customer Subscriptions"
            title={
                <LabelText
                    label={{
                        key: 'page.subscriptions.title',
                        fallback: 'Customer Subscriptions',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.subscriptions.description',
                        fallback:
                            'Recurring customer subscriptions with lifecycle actions, plan changes and billing history.',
                    }}
                />
            }
        >
            <CustomerSubscriptionsList />
        </FxPageShell>
    );
}
