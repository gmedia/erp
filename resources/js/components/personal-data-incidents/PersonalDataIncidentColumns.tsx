'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import type {
    IncidentDeadlineState,
    IncidentSeverity,
    IncidentStatus,
    PersonalDataIncident,
} from './types';

const STATUS_VARIANT: Record<IncidentStatus, BadgeVariant> = {
    detected: 'warning',
    assessing: 'info',
    notified: 'info',
    closed: 'success',
};

const SEVERITY_VARIANT: Record<IncidentSeverity, BadgeVariant> = {
    low: 'neutral',
    medium: 'info',
    high: 'warning',
    critical: 'destructive',
};

const DEADLINE_VARIANT: Record<IncidentDeadlineState, BadgeVariant> = {
    on_track: 'success',
    approaching: 'warning',
    overdue: 'destructive-soft',
};

export function IncidentStatusBadge({
    incident,
}: Readonly<{ incident: PersonalDataIncident }>) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col items-start gap-1">
            <Badge variant={STATUS_VARIANT[incident.status]}>
                {t(`personal_data_incident.status.${incident.status}`)}
            </Badge>
            {incident.close_pending ? (
                <Badge variant="warning">
                    {t('personal_data_incident.status.close_pending')}
                </Badge>
            ) : null}
        </div>
    );
}

export function IncidentSeverityBadge({
    severity,
}: Readonly<{ severity: IncidentSeverity }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={SEVERITY_VARIANT[severity]}>
            {t(`personal_data_incident.severity.${severity}`)}
        </Badge>
    );
}

export function IncidentDeadlineCell({
    incident,
}: Readonly<{ incident: PersonalDataIncident }>) {
    const { t } = useTranslation();
    const hours = incident.remaining_hours;

    return (
        <div className="space-y-1 text-xs">
            <div className="whitespace-nowrap">
                {formatDateTime(incident.deadline_at)}
            </div>
            {incident.deadline_state ? (
                <Badge variant={DEADLINE_VARIANT[incident.deadline_state]}>
                    {hours === null
                        ? t(
                              `personal_data_incident.deadline.${incident.deadline_state}`,
                          )
                        : hours < 0
                          ? t(
                                'personal_data_incident.deadline.remaining_overdue',
                                {
                                    hours: String(Math.abs(hours)),
                                },
                            )
                          : t('personal_data_incident.deadline.remaining', {
                                hours: String(hours),
                            })}
                </Badge>
            ) : null}
        </div>
    );
}

function IncidentTitleCell({
    incident,
}: Readonly<{ incident: PersonalDataIncident }>) {
    return (
        <div className="max-w-64 min-w-0">
            <div className="font-medium text-foreground">
                {incident.incident_number}
            </div>
            <div
                className="truncate text-xs text-muted-foreground"
                title={incident.title}
            >
                {incident.title}
            </div>
        </div>
    );
}

export const personalDataIncidentColumns: ColumnDef<PersonalDataIncident>[] = [
    financeColumn<PersonalDataIncident>({
        id: 'incident_number',
        label: {
            key: 'personal_data_incident.list.incident',
            fallback: 'Incident',
        },
        accessorKey: 'incident_number',
        mobile: 'title',
        identity: true,
        cell: (incident) => <IncidentTitleCell incident={incident} />,
    }),
    financeColumn<PersonalDataIncident>({
        id: 'severity',
        label: {
            key: 'personal_data_incident.list.severity',
            fallback: 'Severity',
        },
        accessorKey: 'severity',
        mobile: 'subtitle',
        cell: (incident) => (
            <IncidentSeverityBadge severity={incident.severity} />
        ),
    }),
    financeColumn<PersonalDataIncident>({
        id: 'detected_at',
        label: {
            key: 'personal_data_incident.list.detected',
            fallback: 'Detected',
        },
        accessorKey: 'detected_at',
        mobile: 'detail',
        cell: (incident) => (
            <span className="text-xs whitespace-nowrap">
                {formatDateTime(incident.detected_at)}
            </span>
        ),
    }),
    financeColumn<PersonalDataIncident>({
        id: 'deadline_at',
        label: {
            key: 'personal_data_incident.deadline.label',
            fallback: '72h deadline',
        },
        accessorKey: 'deadline_at',
        mobile: 'detail',
        cell: (incident) => <IncidentDeadlineCell incident={incident} />,
    }),
    financeColumn<PersonalDataIncident>({
        id: 'status',
        label: {
            key: 'personal_data_incident.list.status',
            fallback: 'Status',
        },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (incident) => <IncidentStatusBadge incident={incident} />,
    }),
    financeActionsColumn<PersonalDataIncident>(),
];
