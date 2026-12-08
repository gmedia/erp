'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { BillingRunsList } from '@/components/subscriptions/BillingRunsList';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Subscriptions', titleKey: 'menu.subscriptions', href: '#' },
    {
        title: 'Subscription Billing Runs',
        titleKey: 'menu.subscription_billing_runs',
        href: '/subscriptions/billing-runs',
    },
];

export default function SubscriptionBillingRunsPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Subscription Billing Runs"
            title={
                <LabelText
                    label={{
                        key: 'page.subscriptions.runs.title',
                        fallback: 'Subscription Billing Runs',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.subscriptions.runs.description',
                        fallback:
                            'MRR analytics, billing batch preview and execution, and billing record history with retry.',
                    }}
                />
            }
        >
            <BillingRunsList />
        </FxPageShell>
    );
}
