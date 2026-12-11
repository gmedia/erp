'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import type { PortalAccount } from '@/types/portal';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { formatDateTime } from '@/utils/formatters';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export interface PortalAccountExtraActionHandlers {
    canEdit: boolean;
    onToggleActive: (item: PortalAccount) => void;
    onResetPassword: (item: PortalAccount) => void;
}

const TYPE_LABEL = {
    key: 'portal_ui.accounts.column_type',
    fallback: 'Portal type',
};
const PARTY_LABEL = {
    key: 'portal_ui.accounts.column_party',
    fallback: 'Linked party',
};
const STATUS_LABEL = {
    key: 'portal_ui.accounts.column_status',
    fallback: 'Status',
};
const LAST_LOGIN_LABEL = {
    key: 'portal_ui.accounts.column_last_login',
    fallback: 'Last login',
};

export function portalAccountExtraActions(
    item: PortalAccount,
    actions: PortalAccountExtraActionHandlers,
    t: (key: string, params?: Record<string, string>) => string,
): ReactNode[] {
    if (!actions.canEdit) {
        return [];
    }

    return [
        <DropdownMenuItem
            key="toggle"
            onSelect={() => actions.onToggleActive(item)}
        >
            {item.is_active
                ? t('portal_ui.accounts.deactivate')
                : t('portal_ui.accounts.activate')}
        </DropdownMenuItem>,
        <DropdownMenuItem
            key="reset-password"
            onSelect={() => actions.onResetPassword(item)}
        >
            {t('portal_ui.accounts.reset_password')}
        </DropdownMenuItem>,
    ];
}

function TypeBadge({ item }: Readonly<{ item: PortalAccount }>) {
    const { t } = useTranslation();

    return (
        <Badge variant="outline">
            {t(`portal_ui.accounts.type_${item.portal_type}`)}
        </Badge>
    );
}

function StatusBadge({ item }: Readonly<{ item: PortalAccount }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={item.is_active ? 'success' : 'neutral'}>
            {item.is_active
                ? t('portal_ui.accounts.status_active')
                : t('portal_ui.accounts.status_inactive')}
        </Badge>
    );
}

function LastLoginCell({ item }: Readonly<{ item: PortalAccount }>) {
    const { t } = useTranslation();

    return (
        <span className="text-muted-foreground">
            {item.last_login_at
                ? formatDateTime(item.last_login_at)
                : t('portal_ui.accounts.never_logged_in')}
        </span>
    );
}

export function portalAccountColumns(): ColumnDef<PortalAccount>[] {
    return [
        createTextColumn<PortalAccount>({
            accessorKey: 'name',
            enableSorting: false,
            label: {
                key: 'portal_ui.accounts.column_account',
                fallback: 'Account',
            },
            primary: true,
            mobile: 'title',
            description: (row) => row.email,
        }),
        {
            id: 'portal_type',
            accessorKey: 'portal_type',
            header: () => <LabelText label={TYPE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: TYPE_LABEL,
                ...mobileCardMeta('badge', TYPE_LABEL),
            },
            cell: ({ row }) => <TypeBadge item={row.original} />,
        },
        {
            id: 'party',
            accessorFn: (row) => row.customer?.name ?? row.supplier?.name ?? '',
            header: () => <LabelText label={PARTY_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: PARTY_LABEL,
                ...mobileCardMeta('detail', PARTY_LABEL),
            },
            cell: ({ row }) => (
                <span>
                    {row.original.customer?.name ??
                        row.original.supplier?.name ??
                        '-'}
                </span>
            ),
        },
        {
            id: 'status',
            accessorFn: (row) => (row.is_active ? 'active' : 'inactive'),
            header: () => <LabelText label={STATUS_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: STATUS_LABEL,
                ...mobileCardMeta('badge', STATUS_LABEL),
            },
            cell: ({ row }) => <StatusBadge item={row.original} />,
        },
        {
            id: 'last_login_at',
            accessorKey: 'last_login_at',
            header: () => <LabelText label={LAST_LOGIN_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: LAST_LOGIN_LABEL,
                ...mobileCardMeta('detail', LAST_LOGIN_LABEL),
            },
            cell: ({ row }) => <LastLoginCell item={row.original} />,
        },
        createActionsColumn<PortalAccount>(),
    ];
}
