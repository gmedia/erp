'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { WebhookApiStatusBadge } from '@/components/webhooks-api/WebhookApiStatusBadge';
import { useTranslation } from '@/contexts/i18n-context';
import type { PaymentGatewayConfig } from '@/types/payment-gateway';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

export interface PaymentGatewayExtraActionHandlers {
    canEdit: boolean;
    onCopyWebhook: (item: PaymentGatewayConfig) => void;
    onToggleActive: (item: PaymentGatewayConfig) => void;
}

const DRIVER_LABEL = {
    key: 'page.payment_gateways.column_driver',
    fallback: 'Provider',
};
const MODE_LABEL = {
    key: 'page.payment_gateways.column_mode',
    fallback: 'Mode',
};
const FEE_LABEL = {
    key: 'page.payment_gateways.column_fee',
    fallback: 'Fee policy',
};
const STATUS_LABEL = { key: 'column.status', fallback: 'Status' };

/** Aksi tambahan baris (tanpa edit/hapus): dipakai desktop dan kartu mobile. */
export function paymentGatewayExtraActions(
    item: PaymentGatewayConfig,
    actions: PaymentGatewayExtraActionHandlers,
    t: (key: string) => string,
): ReactNode[] {
    return [
        <DropdownMenuItem
            key="copy-webhook"
            onSelect={() => actions.onCopyWebhook(item)}
        >
            {t('page.payment_gateways.copy_webhook')}
        </DropdownMenuItem>,
        ...(actions.canEdit
            ? [
                  <DropdownMenuItem
                      key="toggle"
                      onSelect={() => actions.onToggleActive(item)}
                  >
                      {item.is_active
                          ? t('page.payment_gateways.deactivate')
                          : t('page.payment_gateways.activate')}
                  </DropdownMenuItem>,
              ]
            : []),
    ];
}

function ModeCell({ item }: Readonly<{ item: PaymentGatewayConfig }>) {
    const { t } = useTranslation();

    return (
        <span>
            {item.is_sandbox
                ? t('page.payment_gateways.mode_sandbox')
                : t('page.payment_gateways.mode_production')}
        </span>
    );
}

function FeeCell({ item }: Readonly<{ item: PaymentGatewayConfig }>) {
    const { t } = useTranslation();

    return (
        <span>{t(`page.payment_gateways.fee_${item.fee_bearing_mode}`)}</span>
    );
}

export function paymentGatewayColumns(): ColumnDef<PaymentGatewayConfig>[] {
    return [
        createTextColumn<PaymentGatewayConfig>({
            accessorKey: 'display_label',
            enableSorting: false,
            label: { key: 'column.name', fallback: 'Name' },
            primary: true,
            mobile: 'title',
            description: (row) => (
                <code className="font-mono">{row.driver}</code>
            ),
        }),
        {
            id: 'driver',
            accessorKey: 'driver',
            header: () => <LabelText label={DRIVER_LABEL} />,
            enableSorting: false,
            meta: { headerLabel: DRIVER_LABEL },
            cell: ({ row }) => (
                <span className="uppercase">{row.original.driver}</span>
            ),
        },
        {
            id: 'mode',
            accessorFn: (row) => (row.is_sandbox ? 'sandbox' : 'production'),
            header: () => <LabelText label={MODE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: MODE_LABEL,
                ...mobileCardMeta('detail', MODE_LABEL),
            },
            cell: ({ row }) => <ModeCell item={row.original} />,
        },
        {
            id: 'fee_bearing_mode',
            accessorKey: 'fee_bearing_mode',
            header: () => <LabelText label={FEE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: FEE_LABEL,
                ...mobileCardMeta('detail', FEE_LABEL),
            },
            cell: ({ row }) => <FeeCell item={row.original} />,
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
            cell: ({ row }) => (
                <WebhookApiStatusBadge
                    status={row.original.is_active ? 'active' : 'inactive'}
                />
            ),
        },
        createActionsColumn<PaymentGatewayConfig>(),
    ];
}
