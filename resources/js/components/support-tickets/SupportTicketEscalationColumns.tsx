'use client';

import { financeColumn } from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import type {
    EscalationLevel,
    EscalationSlaType,
    SupportTicketEscalation,
} from './types';

const LEVEL_VARIANT: Record<EscalationLevel, BadgeVariant> = {
    warning: 'warning',
    breach: 'destructive-soft',
};

function EscalationLevelBadge({ level }: Readonly<{ level: EscalationLevel }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={LEVEL_VARIANT[level]}>
            {t(`support_tickets.escalation.level.${level}`)}
        </Badge>
    );
}

function EscalationSlaTypeCell({
    slaType,
}: Readonly<{ slaType: EscalationSlaType }>) {
    const { t } = useTranslation();

    return (
        <span className="text-sm">
            {t(`support_tickets.escalation.sla_type.${slaType}`)}
        </span>
    );
}

function EscalationTicketCell({
    escalation,
}: Readonly<{ escalation: SupportTicketEscalation }>) {
    const ticket = escalation.ticket;

    if (!ticket) {
        return <span>—</span>;
    }

    return (
        <Link
            to={`/support-tickets/${ticket.ulid}`}
            className="flex min-w-0 flex-col hover:underline"
        >
            <span className="font-medium text-foreground">
                {ticket.ticket_number}
            </span>
            <span className="max-w-56 truncate text-xs text-muted-foreground">
                {ticket.subject}
            </span>
        </Link>
    );
}

function EscalationPriorityCell({
    escalation,
}: Readonly<{ escalation: SupportTicketEscalation }>) {
    const { t } = useTranslation();

    if (!escalation.previous_priority && !escalation.new_priority) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span className="text-sm whitespace-nowrap">
            {escalation.previous_priority
                ? t(`support_tickets.priority.${escalation.previous_priority}`)
                : '—'}
            {' → '}
            {escalation.new_priority
                ? t(`support_tickets.priority.${escalation.new_priority}`)
                : '—'}
        </span>
    );
}

export const supportTicketEscalationColumns: ColumnDef<SupportTicketEscalation>[] =
    [
        financeColumn<SupportTicketEscalation>({
            id: 'level',
            label: {
                key: 'support_tickets.escalations.column.level',
                fallback: 'Level',
            },
            accessorKey: 'level',
            mobile: 'badge',
            cell: (escalation) => (
                <EscalationLevelBadge level={escalation.level} />
            ),
        }),
        financeColumn<SupportTicketEscalation>({
            id: 'sla_type',
            label: {
                key: 'support_tickets.escalations.column.sla_type',
                fallback: 'SLA',
            },
            accessorKey: 'sla_type',
            mobile: 'detail',
            cell: (escalation) => (
                <EscalationSlaTypeCell slaType={escalation.sla_type} />
            ),
        }),
        financeColumn<SupportTicketEscalation>({
            id: 'ticket',
            label: {
                key: 'support_tickets.escalations.column.ticket',
                fallback: 'Ticket',
            },
            accessorFn: (escalation) => escalation.ticket?.ticket_number ?? '',
            mobile: 'title',
            identity: true,
            cell: (escalation) => (
                <EscalationTicketCell escalation={escalation} />
            ),
        }),
        financeColumn<SupportTicketEscalation>({
            id: 'priority',
            label: {
                key: 'support_tickets.escalations.column.priority',
                fallback: 'Priority change',
            },
            accessorFn: (escalation) =>
                `${escalation.previous_priority ?? ''}${escalation.new_priority ?? ''}`,
            mobile: 'detail',
            cell: (escalation) => (
                <EscalationPriorityCell escalation={escalation} />
            ),
        }),
        financeColumn<SupportTicketEscalation>({
            id: 'target',
            label: {
                key: 'support_tickets.escalations.column.target',
                fallback: 'Escalated to',
            },
            accessorFn: (escalation) => escalation.escalated_to?.name ?? '',
            mobile: 'detail',
            cell: (escalation) => (
                <span className="text-sm">
                    {escalation.escalated_to?.name ?? '—'}
                </span>
            ),
        }),
        financeColumn<SupportTicketEscalation>({
            id: 'triggered_at',
            label: {
                key: 'support_tickets.escalations.column.triggered_at',
                fallback: 'Triggered at',
            },
            accessorKey: 'triggered_at',
            mobile: 'detail',
            cell: (escalation) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDateTime(escalation.triggered_at)}
                </span>
            ),
        }),
    ];
