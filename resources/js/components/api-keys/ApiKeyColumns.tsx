'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { BadgeList } from '@/components/webhooks-api/BadgeList';
import { WebhookApiStatusBadge } from '@/components/webhooks-api/WebhookApiStatusBadge';
import { useTranslation } from '@/contexts/i18n-context';
import type { ApiKey } from '@/types/api-key';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export interface ApiKeyExtraActionHandlers {
    canRotate: boolean;
    canRevoke: boolean;
    onRotate: (item: ApiKey) => void;
    onRevoke: (item: ApiKey) => void;
    onUsage: (item: ApiKey) => void;
}

export interface ApiKeyColumnOptions {
    companyNames: Record<number, string>;
}

const SCOPE_LABEL = {
    key: 'column.api_key_scope',
    fallback: 'Company / Branch',
};
const SCOPES_LABEL = { key: 'column.api_key_scopes', fallback: 'Scopes' };
const RATE_LABEL = { key: 'column.rate_limit', fallback: 'Rate limit' };
const EXPIRES_LABEL = { key: 'column.expires_at', fallback: 'Expires' };
const STATUS_LABEL = { key: 'column.status', fallback: 'Status' };

function ApiKeyScopeCell({
    item,
    companyNames,
}: Readonly<{ item: ApiKey; companyNames: Record<number, string> }>) {
    const { t } = useTranslation();
    const company = companyNames[item.company_id];
    const branch = item.branch?.name ?? t('page.webhooks_api.all_branches');

    return <span>{company ? `${company} / ${branch}` : branch}</span>;
}

/** Aksi tambahan baris (tanpa edit/hapus): dipakai desktop dan kartu mobile. */
export function apiKeyExtraActions(
    item: ApiKey,
    actions: ApiKeyExtraActionHandlers,
    t: (key: string) => string,
): ReactNode[] {
    const revoked = item.status === 'revoked';

    return [
        <DropdownMenuItem key="usage" onSelect={() => actions.onUsage(item)}>
            {t('page.api_keys.usage_logs')}
        </DropdownMenuItem>,
        ...(actions.canRotate && !revoked
            ? [
                  <DropdownMenuItem
                      key="rotate"
                      onSelect={() => actions.onRotate(item)}
                  >
                      {t('page.api_keys.rotate')}
                  </DropdownMenuItem>,
              ]
            : []),
        ...(actions.canRevoke && !revoked
            ? [
                  <DropdownMenuItem
                      key="revoke"
                      className="text-destructive-foreground focus:text-destructive-foreground"
                      onSelect={() => actions.onRevoke(item)}
                  >
                      {t('page.api_keys.revoke')}
                  </DropdownMenuItem>,
              ]
            : []),
    ];
}

export function apiKeyColumns(
    options: ApiKeyColumnOptions,
): ColumnDef<ApiKey>[] {
    return [
        createTextColumn<ApiKey>({
            accessorKey: 'name',
            enableSorting: false,
            label: { key: 'column.name', fallback: 'Name' },
            primary: true,
            mobile: 'title',
            description: (row) => (
                <code className="font-mono">{row.masked_key}</code>
            ),
        }),
        {
            id: 'scope',
            accessorFn: (row) => row.branch?.name ?? '',
            header: () => <LabelText label={SCOPE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: SCOPE_LABEL,
                ...mobileCardMeta('detail', SCOPE_LABEL),
            },
            cell: ({ row }) => (
                <ApiKeyScopeCell
                    item={row.original}
                    companyNames={options.companyNames}
                />
            ),
        },
        {
            id: 'scopes',
            accessorFn: (row) => row.scopes.join(','),
            header: () => <LabelText label={SCOPES_LABEL} />,
            enableSorting: false,
            meta: { headerLabel: SCOPES_LABEL },
            cell: ({ row }) => <BadgeList items={row.original.scopes} />,
        },
        {
            id: 'rate_limit_per_minute',
            accessorFn: (row) => row.rate_limit_per_minute,
            header: () => <LabelText label={RATE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: RATE_LABEL,
                ...mobileCardMeta('detail', RATE_LABEL),
            },
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {row.original.rate_limit_per_minute}/
                    <LabelText
                        label={{
                            key: 'page.api_keys.per_minute',
                            fallback: 'min',
                        }}
                    />
                </span>
            ),
        },
        {
            id: 'expires_at',
            accessorKey: 'expires_at',
            header: () => <LabelText label={EXPIRES_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: EXPIRES_LABEL,
                ...mobileCardMeta('detail', EXPIRES_LABEL),
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap">
                    {formatDateTimeByRegionalSettings(row.original.expires_at, {
                        fallback: '-',
                    })}
                </span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            header: () => <LabelText label={STATUS_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: STATUS_LABEL,
                ...mobileCardMeta('badge', STATUS_LABEL),
            },
            cell: ({ row }) => (
                <WebhookApiStatusBadge status={row.original.status} />
            ),
        },
        createActionsColumn<ApiKey>(),
    ];
}
