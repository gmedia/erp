'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import type { SubscriptionBillingRecord } from '@/types/subscription';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { createMetaColumn } from '@/utils/meta-column';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import { BillingRecordStatusBadge } from './SubscriptionBadges';
import { customerInvoiceSearchUrl } from './subscription-helpers';

export interface BillingRunColumnActions {
    canRetry: boolean;
    onRetry: (record: SubscriptionBillingRecord) => void;
}

/** Status tampilan: `failed` (turunan backend) menggantikan `pending` yang menyimpan galat. */
export function displayStatus(record: SubscriptionBillingRecord): string {
    return record.is_failed ? 'failed' : record.status;
}

export function createBillingRunColumns(
    actions: BillingRunColumnActions,
): ColumnDef<SubscriptionBillingRecord>[] {
    return [
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'period',
            accessor: 'period_start',
            label: {
                key: 'page.subscriptions.runs.col.period',
                fallback: 'Period',
            },
            mobile: 'title',
            cell: ({ row }) => (
                <span className="font-medium text-foreground">
                    {formatDateByRegionalSettings(row.original.period_start)} –{' '}
                    {formatDateByRegionalSettings(row.original.period_end)}
                </span>
            ),
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'subscription',
            accessor: (row) => row.subscription?.subscription_number ?? '',
            label: {
                key: 'page.subscriptions.runs.col.subscription',
                fallback: 'Subscription',
            },
            mobile: 'subtitle',
            cell: ({ row }) =>
                row.original.subscription?.subscription_number ?? '-',
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'customer',
            accessor: (row) => row.subscription?.customer_name ?? '',
            label: {
                key: 'page.subscriptions.runs.col.customer',
                fallback: 'Customer',
            },
            mobile: 'detail',
            cell: ({ row }) => row.original.subscription?.customer_name ?? '-',
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'billing_type',
            accessor: 'billing_type',
            label: {
                key: 'page.subscriptions.runs.col.type',
                fallback: 'Type',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <LabelText
                    label={{
                        key: `page.subscriptions.billing.type.${row.original.billing_type}`,
                        fallback: row.original.billing_type,
                    }}
                />
            ),
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'total',
            accessor: 'total',
            label: {
                key: 'page.subscriptions.runs.col.total',
                fallback: 'Total',
            },
            mobile: 'amount',
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {formatCurrencyByRegionalSettings(row.original.total)}
                </span>
            ),
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'invoice',
            accessor: (row) => row.invoice?.invoice_number ?? '',
            label: {
                key: 'page.subscriptions.runs.col.invoice',
                fallback: 'Invoice',
            },
            mobile: 'detail',
            cell: ({ row }) =>
                row.original.invoice ? (
                    <Link
                        className="text-info underline-offset-2 hover:underline"
                        to={customerInvoiceSearchUrl(
                            row.original.invoice.invoice_number,
                        )}
                    >
                        {row.original.invoice.invoice_number}
                    </Link>
                ) : (
                    '-'
                ),
        }),
        createMetaColumn<SubscriptionBillingRecord>({
            id: 'status',
            accessor: (row) => displayStatus(row),
            label: {
                key: 'page.subscriptions.runs.col.status',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <div className="flex flex-col items-start gap-1">
                    <BillingRecordStatusBadge
                        status={displayStatus(row.original)}
                    />
                    {row.original.is_failed && row.original.error_message ? (
                        <span className="max-w-44 text-xs break-words whitespace-normal text-destructive-foreground">
                            {row.original.error_message}
                        </span>
                    ) : null}
                </div>
            ),
        }),
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) =>
                actions.canRetry && row.original.is_failed ? (
                    <GenericActions
                        item={row.original}
                        extraItems={[
                            <DropdownMenuItem
                                key="retry"
                                onSelect={() => actions.onRetry(row.original)}
                            >
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.runs.retry.action',
                                        fallback: 'Retry Failed Record',
                                    }}
                                />
                            </DropdownMenuItem>,
                        ]}
                    />
                ) : null,
        },
    ];
}
