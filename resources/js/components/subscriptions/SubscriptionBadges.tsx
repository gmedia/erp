'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';

const SUBSCRIPTION_STATUS_VARIANT: Record<string, BadgeVariant> = {
    draft: 'neutral',
    trial: 'info',
    active: 'success',
    paused: 'warning',
    past_due: 'destructive-soft',
    cancelled: 'destructive-soft',
    expired: 'outline',
};

const BILLING_RECORD_STATUS_VARIANT: Record<string, BadgeVariant> = {
    pending: 'warning',
    failed: 'destructive-soft',
    paid: 'success',
    overdue: 'destructive-soft',
    cancelled: 'neutral',
};

export function SubscriptionStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <Badge variant={SUBSCRIPTION_STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.subscriptions.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}

export function BillingRecordStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <Badge variant={BILLING_RECORD_STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.subscriptions.billing.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}

export function ActiveBadge({ active }: Readonly<{ active: boolean }>) {
    return (
        <Badge variant={active ? 'success' : 'neutral'}>
            <LabelText
                label={
                    active
                        ? { key: 'status.active', fallback: 'Active' }
                        : { key: 'status.inactive', fallback: 'Inactive' }
                }
            />
        </Badge>
    );
}
