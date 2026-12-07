'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';

const VARIANTS: Record<string, BadgeVariant> = {
    active: 'success',
    revoked: 'destructive-soft',
    expired: 'destructive-soft',
    inactive: 'neutral',
    tripped: 'destructive-soft',
    pending: 'warning',
    delivered: 'success',
    failed: 'destructive-soft',
    dead_letter: 'destructive',
};

/** Badge status API key / endpoint / pengiriman; label dari `page.webhooks_api.status_*`. */
export function WebhookApiStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={VARIANTS[status] ?? 'neutral'}>
            {t(`page.webhooks_api.status_${status}`)}
        </Badge>
    );
}
