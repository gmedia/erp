'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { SubscriptionPlansTable } from '@/components/subscriptions/SubscriptionPlansTab';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Subscriptions', titleKey: 'menu.subscriptions', href: '#' },
    {
        title: 'Subscription Plans',
        titleKey: 'menu.subscription_plans',
        href: '/subscriptions/plans',
    },
];

export default function SubscriptionPlansPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Subscription Plans"
            title={
                <LabelText
                    label={{
                        key: 'page.subscriptions.plan.title',
                        fallback: 'Subscription Plans',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.subscriptions.plan.description',
                        fallback:
                            'Recurring billing plans with interval, price, trial period and tax settings.',
                    }}
                />
            }
        >
            <SubscriptionPlansTable />
        </FxPageShell>
    );
}
