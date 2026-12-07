'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { BadgeList } from '@/components/webhooks-api/BadgeList';
import { WebhookApiStatusBadge } from '@/components/webhooks-api/WebhookApiStatusBadge';
import { useTranslation } from '@/contexts/i18n-context';
import type { WebhookEndpoint } from '@/types/webhook';
import { createTextColumn } from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import {
    createCustomActionsColumn,
    mobileCardMeta,
} from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

export interface WebhookColumnActions {
    canEdit: boolean;
    canRotate: boolean;
    canTest: boolean;
    canDelete: boolean;
    onEdit: (item: WebhookEndpoint) => void;
    onRotate: (item: WebhookEndpoint) => void;
    onTest: (item: WebhookEndpoint) => void;
    onReenable: (item: WebhookEndpoint) => void;
    onDelete: (item: WebhookEndpoint) => void;
    onDeliveries: (item: WebhookEndpoint) => void;
}

const EVENTS_LABEL = { key: 'column.webhook_events', fallback: 'Events' };
const FAILURES_LABEL = {
    key: 'column.consecutive_failures',
    fallback: 'Consecutive failures',
};
const ROTATION_LABEL = {
    key: 'column.secret_rotation',
    fallback: 'Secret rotation',
};
const STATUS_LABEL = { key: 'column.status', fallback: 'Status' };

/** Status endpoint: aktif, nonaktif manual, atau circuit breaker terpicu. */
export function endpointStatus(item: WebhookEndpoint): string {
    if (item.is_active) return 'active';

    return item.disabled_reason === 'circuit_breaker_threshold_reached'
        ? 'tripped'
        : 'inactive';
}

function WebhookRotationCell({ item }: Readonly<{ item: WebhookEndpoint }>) {
    const { t } = useTranslation();

    if (!item.rotation_grace_active) {
        return <span>-</span>;
    }

    return (
        <Badge variant="info" title={item.previous_secret_expires_at ?? ''}>
            {t('page.webhooks.rotation_grace_badge')}
        </Badge>
    );
}

function WebhookRowActions({
    item,
    actions,
}: Readonly<{ item: WebhookEndpoint; actions: WebhookColumnActions }>) {
    const { t } = useTranslation();
    const tripped = endpointStatus(item) === 'tripped';

    return (
        <GenericActions
            item={item}
            onEdit={actions.canEdit ? actions.onEdit : undefined}
            onDelete={actions.canDelete ? actions.onDelete : undefined}
            extraItems={[
                <DropdownMenuItem
                    key="deliveries"
                    onSelect={() => actions.onDeliveries(item)}
                >
                    {t('page.webhooks.deliveries')}
                </DropdownMenuItem>,
                ...(actions.canRotate
                    ? [
                          <DropdownMenuItem
                              key="rotate"
                              onSelect={() => actions.onRotate(item)}
                          >
                              {t('page.webhooks.rotate_secret')}
                          </DropdownMenuItem>,
                      ]
                    : []),
                ...(actions.canTest && item.is_active
                    ? [
                          <DropdownMenuItem
                              key="test"
                              onSelect={() => actions.onTest(item)}
                          >
                              {t('page.webhooks.test_ping')}
                          </DropdownMenuItem>,
                      ]
                    : []),
                ...(actions.canEdit && !item.is_active
                    ? [
                          <DropdownMenuItem
                              key="reenable"
                              onSelect={() => actions.onReenable(item)}
                          >
                              {tripped
                                  ? t('page.webhooks.reenable_tripped')
                                  : t('page.webhooks.reenable')}
                          </DropdownMenuItem>,
                      ]
                    : []),
            ]}
        />
    );
}

export function webhookColumns(
    actions: WebhookColumnActions,
): ColumnDef<WebhookEndpoint>[] {
    return [
        createTextColumn<WebhookEndpoint>({
            accessorKey: 'name',
            label: { key: 'column.name', fallback: 'Name' },
            primary: true,
            mobile: 'title',
            description: (row) => <span className="font-mono">{row.url}</span>,
        }),
        {
            id: 'events',
            accessorFn: (row) => row.events.join(','),
            header: () => <LabelText label={EVENTS_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: EVENTS_LABEL,
                ...mobileCardMeta('detail', EVENTS_LABEL),
            },
            cell: ({ row }) => <BadgeList items={row.original.events} />,
        },
        {
            id: 'consecutive_failures',
            accessorKey: 'consecutive_failures',
            header: () => <LabelText label={FAILURES_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: FAILURES_LABEL,
                ...mobileCardMeta('detail', FAILURES_LABEL),
            },
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {row.original.consecutive_failures}
                </span>
            ),
        },
        {
            id: 'secret_rotation',
            accessorKey: 'rotation_grace_active',
            header: () => <LabelText label={ROTATION_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: ROTATION_LABEL,
                ...mobileCardMeta('detail', ROTATION_LABEL),
            },
            cell: ({ row }) => <WebhookRotationCell item={row.original} />,
        },
        {
            id: 'last_delivered_at',
            accessorKey: 'last_delivered_at',
            header: () => (
                <LabelText
                    label={{
                        key: 'column.last_delivered_at',
                        fallback: 'Last delivered',
                    }}
                />
            ),
            enableSorting: false,
            meta: {
                headerLabel: {
                    key: 'column.last_delivered_at',
                    fallback: 'Last delivered',
                },
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap">
                    {formatDateTimeByRegionalSettings(
                        row.original.last_delivered_at,
                        { fallback: '-' },
                    )}
                </span>
            ),
        },
        {
            id: 'status',
            accessorFn: (row) => endpointStatus(row),
            header: () => <LabelText label={STATUS_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: STATUS_LABEL,
                ...mobileCardMeta('badge', STATUS_LABEL),
            },
            cell: ({ row }) => (
                <WebhookApiStatusBadge status={endpointStatus(row.original)} />
            ),
        },
        createCustomActionsColumn<WebhookEndpoint>((item) => (
            <WebhookRowActions item={item} actions={actions} />
        )),
    ];
}
