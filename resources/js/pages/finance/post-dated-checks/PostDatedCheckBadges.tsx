'use client';

import type { FinanceDirection } from '@/components/finance/useEligibleDocuments';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { PostDatedCheckStatus } from './post-dated-checks-helpers';

const STATUS_VARIANTS: Record<PostDatedCheckStatus, BadgeVariant> = {
    received: 'warning',
    deposited: 'info',
    cleared: 'success',
    bounced: 'destructive-soft',
};

export function PostDatedCheckStatusBadge({
    status,
}: Readonly<{ status: PostDatedCheckStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'outline'}>
            {t(`page.post_dated_checks.status.${status}`)}
        </Badge>
    );
}

export function PostDatedCheckDirectionBadge({
    direction,
}: Readonly<{ direction: FinanceDirection }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={direction === 'receivable' ? 'info' : 'warning'}>
            {t(`page.post_dated_checks.direction.${direction}`)}
        </Badge>
    );
}
