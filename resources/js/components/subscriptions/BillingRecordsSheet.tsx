'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type {
    CustomerSubscription,
    SubscriptionBillingRecord,
} from '@/types/subscription';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { BillingRecordStatusBadge } from './SubscriptionBadges';
import {
    SUBSCRIPTION_BILLING_RECORD_API,
    customerInvoiceSearchUrl,
} from './subscription-helpers';

interface BillingRecordsResponse {
    data: SubscriptionBillingRecord[];
    meta: { current_page: number; last_page: number; total: number };
}

const PER_PAGE = 15;

/** Drawer riwayat `subscription_billing_records` untuk satu langganan. */
export function BillingRecordsSheet({
    subscription,
    onClose,
}: Readonly<{
    subscription: CustomerSubscription | null;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const subscriptionId = subscription?.id ?? null;

    useEffect(() => {
        setPage(1);
    }, [subscriptionId]);

    const query = useQuery({
        queryKey: ['subscription-billing-records', subscriptionId, page],
        enabled: subscriptionId !== null,
        queryFn: async () => {
            const response = await axiosInstance.get<BillingRecordsResponse>(
                SUBSCRIPTION_BILLING_RECORD_API,
                {
                    params: {
                        customer_subscription_id: subscriptionId,
                        page,
                        per_page: PER_PAGE,
                    },
                },
            );
            return response.data;
        },
    });

    const records = query.data?.data ?? [];
    const lastPage = query.data?.meta.last_page ?? 1;

    return (
        <Sheet
            open={subscription !== null}
            onOpenChange={(next) => {
                if (!next) onClose();
            }}
        >
            <SheetContent
                side="right"
                className="w-full overflow-y-auto sm:max-w-lg"
            >
                <SheetHeader>
                    <SheetTitle>
                        {t('page.subscriptions.billing.title')}
                    </SheetTitle>
                    <SheetDescription>
                        {subscription
                            ? `${subscription.subscription_number} · ${subscription.customer?.name ?? ''}`
                            : ''}
                    </SheetDescription>
                </SheetHeader>
                <div
                    className="flex flex-col gap-3 px-4 pb-4"
                    data-testid="billing-records"
                >
                    {query.isLoading ? (
                        <p className="text-sm text-muted-foreground">
                            {t('common.loading')}
                        </p>
                    ) : null}
                    {query.isError ? (
                        <p
                            className="text-sm text-destructive-foreground"
                            role="alert"
                            data-testid="billing-records-error"
                        >
                            {t('page.subscriptions.billing.load_failed')}
                        </p>
                    ) : null}
                    {!query.isLoading &&
                    !query.isError &&
                    records.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('page.subscriptions.billing.empty')}
                        </p>
                    ) : null}
                    {records.map((record) => (
                        <article
                            key={record.id}
                            className="space-y-2 rounded-md border p-3"
                            data-testid="billing-record"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-sm font-medium">
                                    {formatDateByRegionalSettings(
                                        record.period_start,
                                    )}{' '}
                                    –{' '}
                                    {formatDateByRegionalSettings(
                                        record.period_end,
                                    )}
                                </span>
                                <BillingRecordStatusBadge
                                    status={record.status}
                                />
                            </div>
                            <dl className="grid grid-cols-2 gap-1 text-sm">
                                <dt className="text-muted-foreground">
                                    <LabelText
                                        label={{
                                            key: 'page.subscriptions.billing.type',
                                            fallback: 'Type',
                                        }}
                                    />
                                </dt>
                                <dd className="text-right">
                                    <LabelText
                                        label={{
                                            key: `page.subscriptions.billing.type.${record.billing_type}`,
                                            fallback: record.billing_type,
                                        }}
                                    />
                                </dd>
                                <dt className="text-muted-foreground">
                                    <LabelText
                                        label={{
                                            key: 'page.subscriptions.billing.total',
                                            fallback: 'Total',
                                        }}
                                    />
                                </dt>
                                <dd className="text-right font-medium tabular-nums">
                                    {formatCurrencyByRegionalSettings(
                                        record.total,
                                    )}
                                </dd>
                                <dt className="text-muted-foreground">
                                    <LabelText
                                        label={{
                                            key: 'page.subscriptions.billing.invoice',
                                            fallback: 'Invoice',
                                        }}
                                    />
                                </dt>
                                <dd className="text-right">
                                    {record.invoice ? (
                                        <Link
                                            className="text-info underline-offset-2 hover:underline"
                                            to={customerInvoiceSearchUrl(
                                                record.invoice.invoice_number,
                                            )}
                                        >
                                            {record.invoice.invoice_number}
                                        </Link>
                                    ) : (
                                        '-'
                                    )}
                                </dd>
                            </dl>
                            {record.error_message ? (
                                <p className="text-xs text-destructive-foreground">
                                    {record.error_message}
                                </p>
                            ) : null}
                        </article>
                    ))}
                    {lastPage > 1 ? (
                        <div className="flex items-center justify-between gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={page <= 1}
                                onClick={() => setPage((p) => p - 1)}
                            >
                                {t('page.subscriptions.billing.previous')}
                            </Button>
                            <span className="text-xs text-muted-foreground">
                                {page} / {lastPage}
                            </span>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={page >= lastPage}
                                onClick={() => setPage((p) => p + 1)}
                            >
                                {t('page.subscriptions.billing.next')}
                            </Button>
                        </div>
                    ) : null}
                </div>
            </SheetContent>
        </Sheet>
    );
}
