'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import type { PersonalDataRequest, RequestStatus } from './types';

const STATUS_VARIANT: Record<RequestStatus, BadgeVariant> = {
    received: 'warning',
    verified: 'info',
    approved: 'info',
    completed: 'success',
    rejected: 'destructive-soft',
};

export function RequestStatusBadge({
    status,
}: Readonly<{ status: RequestStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANT[status]}>
            {t(`personal_data.status.${status}`)}
        </Badge>
    );
}

export function NotificationBadge({
    request,
}: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();
    const state = request.notification_state;

    if (state !== 'missing' && state !== 'outside_window') {
        return null;
    }

    return (
        <Badge variant="warning">
            {t(`personal_data.notification.${state}`)}
        </Badge>
    );
}

export function DeadlineCell({
    request,
}: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();

    return (
        <div className="space-y-1 text-xs">
            <div className="whitespace-nowrap">
                {formatDateTime(request.due_at)}
            </div>
            {request.type === 'deletion' ? (
                <div className="text-muted-foreground">
                    {t('personal_data.deadline.internal_target')}
                </div>
            ) : null}
            {request.deadline_state ? (
                <Badge
                    variant={
                        request.deadline_state === 'overdue'
                            ? 'destructive-soft'
                            : 'warning'
                    }
                >
                    {t(`personal_data.deadline.${request.deadline_state}`)}
                </Badge>
            ) : null}
        </div>
    );
}

function RequestCell({ request }: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();

    return (
        <div>
            <div className="font-medium text-foreground">
                {request.request_number}
            </div>
            <div className="text-xs text-muted-foreground">
                {t(`personal_data.type.${request.type}`)}
            </div>
        </div>
    );
}

function SubjectCell({ request }: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();

    return (
        <div className="max-w-56 min-w-0">
            <div className="truncate" title={request.subject.name ?? undefined}>
                {request.subject.name ?? '—'}
            </div>
            <div className="text-xs text-muted-foreground">
                {t(`personal_data.subject.${request.subject.type}`)}
            </div>
        </div>
    );
}

export const personalDataRequestColumns: ColumnDef<PersonalDataRequest>[] = [
    financeColumn<PersonalDataRequest>({
        id: 'request_number',
        label: { key: 'personal_data.list.request', fallback: 'Request' },
        accessorKey: 'request_number',
        mobile: 'title',
        identity: true,
        cell: (request) => <RequestCell request={request} />,
    }),
    financeColumn<PersonalDataRequest>({
        id: 'subject',
        label: { key: 'personal_data.list.subject', fallback: 'Person' },
        accessorFn: (request) => request.subject.name,
        mobile: 'subtitle',
        cell: (request) => <SubjectCell request={request} />,
    }),
    financeColumn<PersonalDataRequest>({
        id: 'received_at',
        label: { key: 'personal_data.list.received', fallback: 'Received' },
        accessorKey: 'received_at',
        mobile: 'detail',
        cell: (request) => (
            <span className="text-xs whitespace-nowrap">
                {formatDateTime(request.received_at)}
            </span>
        ),
    }),
    financeColumn<PersonalDataRequest>({
        id: 'due_at',
        label: { key: 'personal_data.list.deadline', fallback: 'Deadline' },
        accessorKey: 'due_at',
        mobile: 'detail',
        cell: (request) => <DeadlineCell request={request} />,
    }),
    financeColumn<PersonalDataRequest>({
        id: 'status',
        label: { key: 'personal_data.list.status', fallback: 'Status' },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (request) => (
            <div className="flex flex-col items-start gap-1">
                <RequestStatusBadge status={request.status} />
                <NotificationBadge request={request} />
            </div>
        ),
    }),
    financeActionsColumn<PersonalDataRequest>(),
];
