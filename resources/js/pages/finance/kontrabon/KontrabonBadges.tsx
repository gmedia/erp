'use client';

import type { FinanceDirection } from '@/components/finance/useEligibleDocuments';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { KontrabonStatus } from './kontrabon-helpers';

const STATUS_VARIANTS: Record<KontrabonStatus, BadgeVariant> = {
    draft: 'neutral',
    submitted: 'warning',
    acknowledged: 'info',
    completed: 'success',
    cancelled: 'destructive-soft',
};

export function KontrabonStatusBadge({
    status,
}: Readonly<{ status: KontrabonStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'outline'}>
            {t(`page.kontrabon.status.${status}`)}
        </Badge>
    );
}

export function KontrabonDirectionBadge({
    direction,
}: Readonly<{ direction: FinanceDirection }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={direction === 'receivable' ? 'info' : 'warning'}>
            {t(`page.kontrabon.direction.${direction}`)}
        </Badge>
    );
}
