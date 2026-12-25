'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { CustomerDownPaymentStatus } from './customer-down-payments-helpers';

const STATUS_VARIANTS: Record<CustomerDownPaymentStatus, BadgeVariant> = {
    draft: 'outline',
    confirmed: 'info',
    partially_applied: 'warning',
    fully_applied: 'success',
    void: 'destructive-soft',
};

const ALLOCATION_VARIANTS: Record<string, BadgeVariant> = {
    active: 'success',
    reversed: 'destructive-soft',
};

export function CustomerDownPaymentStatusBadge({
    status,
}: Readonly<{ status: CustomerDownPaymentStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'outline'}>
            {t(`page.customer_down_payments.status.${status}`)}
        </Badge>
    );
}

export function CustomerDownPaymentAllocationStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={ALLOCATION_VARIANTS[status] ?? 'outline'}>
            {t(`page.customer_down_payments.allocation_status.${status}`)}
        </Badge>
    );
}
