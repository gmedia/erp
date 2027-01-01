'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { TicketPriority, TicketSlaState, TicketStatus } from './types';

const STATUS_VARIANT: Record<TicketStatus, BadgeVariant> = {
    open: 'info',
    in_progress: 'default',
    waiting_customer: 'warning',
    resolved: 'success',
    closed: 'neutral',
};

const PRIORITY_VARIANT: Record<TicketPriority, BadgeVariant> = {
    low: 'neutral',
    normal: 'secondary',
    high: 'warning',
    urgent: 'destructive-soft',
};

const SLA_VARIANT: Record<TicketSlaState, BadgeVariant> = {
    on_track: 'success',
    approaching: 'warning',
    overdue: 'destructive-soft',
    met: 'info',
};

export function TicketStatusBadge({
    status,
}: Readonly<{ status: TicketStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANT[status]}>
            {t(`support_tickets.status.${status}`)}
        </Badge>
    );
}

export function TicketPriorityBadge({
    priority,
}: Readonly<{ priority: TicketPriority }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={PRIORITY_VARIANT[priority]}>
            {t(`support_tickets.priority.${priority}`)}
        </Badge>
    );
}

export function TicketSlaBadge({
    slaState,
}: Readonly<{ slaState: TicketSlaState }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={SLA_VARIANT[slaState]}>
            {t(`support_tickets.sla.${slaState}`)}
        </Badge>
    );
}
