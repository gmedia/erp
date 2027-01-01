'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { useTranslation } from '@/contexts/i18n-context';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import {
    TicketPriorityBadge,
    TicketSlaBadge,
    TicketStatusBadge,
} from './SupportTicketBadges';
import type { SupportTicket } from './types';

function TicketIdentityCell({ ticket }: Readonly<{ ticket: SupportTicket }>) {
    return (
        <div className="min-w-0">
            <Link
                to={`/support-tickets/${ticket.ulid}`}
                className="font-medium text-foreground hover:underline"
            >
                {ticket.ticket_number}
            </Link>
            <div className="truncate text-xs text-muted-foreground">
                {ticket.subject}
            </div>
        </div>
    );
}

function CategoryLabel({ category }: Readonly<{ category: string }>) {
    const { t } = useTranslation();

    return (
        <span className="text-xs text-muted-foreground">
            {t(`support_tickets.category.${category}`)}
        </span>
    );
}

function AssigneeLabel({ ticket }: Readonly<{ ticket: SupportTicket }>) {
    const { t } = useTranslation();

    return (
        <span className="text-sm">
            {ticket.assignee?.name ?? t('support_tickets.detail.unassigned')}
        </span>
    );
}

export const supportTicketColumns: ColumnDef<SupportTicket>[] = [
    financeColumn<SupportTicket>({
        id: 'ticket_number',
        label: { key: 'support_tickets.column.ticket', fallback: 'Ticket' },
        accessorKey: 'ticket_number',
        mobile: 'title',
        identity: true,
        cell: (ticket) => <TicketIdentityCell ticket={ticket} />,
    }),
    financeColumn<SupportTicket>({
        id: 'customer',
        label: { key: 'support_tickets.column.customer', fallback: 'Customer' },
        accessorFn: (ticket) => ticket.customer?.name ?? '',
        mobile: 'subtitle',
        cell: (ticket) => (
            <div className="max-w-48 min-w-0 truncate">
                {ticket.customer?.name ?? '—'}
            </div>
        ),
    }),
    financeColumn<SupportTicket>({
        id: 'category',
        label: { key: 'support_tickets.column.category', fallback: 'Category' },
        accessorKey: 'category',
        mobile: 'detail',
        cell: (ticket) => <CategoryLabel category={ticket.category} />,
    }),
    financeColumn<SupportTicket>({
        id: 'priority',
        label: { key: 'support_tickets.column.priority', fallback: 'Priority' },
        accessorKey: 'priority',
        mobile: 'detail',
        cell: (ticket) => <TicketPriorityBadge priority={ticket.priority} />,
    }),
    financeColumn<SupportTicket>({
        id: 'sla_state',
        label: { key: 'support_tickets.column.sla', fallback: 'SLA' },
        accessorKey: 'sla_state',
        mobile: 'detail',
        cell: (ticket) => <TicketSlaBadge slaState={ticket.sla_state} />,
    }),
    financeColumn<SupportTicket>({
        id: 'assignee',
        label: { key: 'support_tickets.column.assignee', fallback: 'Assignee' },
        accessorFn: (ticket) => ticket.assignee?.name ?? '',
        mobile: 'detail',
        cell: (ticket) => <AssigneeLabel ticket={ticket} />,
    }),
    financeColumn<SupportTicket>({
        id: 'status',
        label: { key: 'support_tickets.column.status', fallback: 'Status' },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (ticket) => <TicketStatusBadge status={ticket.status} />,
    }),
    financeActionsColumn<SupportTicket>(),
];
