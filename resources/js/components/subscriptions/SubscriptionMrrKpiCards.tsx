'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type {
    SubscriptionMrrCurrencyTotal,
    SubscriptionMrrSummary,
} from '@/types/subscription';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { ChartLine, TrendingUp, UserMinus, Users } from 'lucide-react';
import {
    SUBSCRIPTION_BILLING_RUN_API,
    SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY,
} from './subscription-helpers';

const BASE_CURRENCY = 'IDR';

/** Mata uang utama kartu: IDR bila ada, selain itu mata uang pertama. */
function primaryTotal(
    totals: SubscriptionMrrCurrencyTotal[],
): SubscriptionMrrCurrencyTotal | null {
    return (
        totals.find((t) => t.currency === BASE_CURRENCY) ?? totals[0] ?? null
    );
}

function OtherCurrencies({
    totals,
    primary,
    field,
}: Readonly<{
    totals: SubscriptionMrrCurrencyTotal[];
    primary: SubscriptionMrrCurrencyTotal | null;
    field: 'mrr' | 'arr';
}>) {
    const others = totals.filter((t) => t.currency !== primary?.currency);

    if (others.length === 0) return null;

    return (
        <ul className="mt-1 space-y-0.5 text-xs text-muted-foreground">
            {others.map((total) => (
                <li key={total.currency} className="tabular-nums">
                    {formatCurrencyByRegionalSettings(total[field], {
                        currency: total.currency,
                    })}
                </li>
            ))}
        </ul>
    );
}

/**
 * Kartu KPI analitik langganan: MRR, ARR, churn 30 hari, dan pelanggan aktif.
 * Seluruh angka dihitung BCMath di backend (`subscription-billing-runs/summary`) dan hanya diformat di sini.
 */
export function SubscriptionMrrKpiCards({
    branchId,
}: Readonly<{ branchId?: string }>) {
    const { t } = useTranslation();
    const { data, isLoading, isError } = useQuery({
        queryKey: [...SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY, branchId ?? ''],
        queryFn: async () => {
            const response = await axiosInstance.get<{
                data: SubscriptionMrrSummary;
            }>(`${SUBSCRIPTION_BILLING_RUN_API}/summary`, {
                params: branchId ? { branch_id: branchId } : undefined,
            });
            return response.data.data;
        },
    });

    if (isError) {
        return (
            <p role="alert" className="text-sm text-destructive-foreground">
                {t('page.subscriptions.runs.kpi.load_failed')}
            </p>
        );
    }

    if (isLoading || !data) {
        return (
            <div
                className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                data-testid="subscription-mrr-kpis-loading"
            >
                {['mrr', 'arr', 'churn', 'subscribers'].map((key) => (
                    <Skeleton key={key} className="h-24 w-full" />
                ))}
            </div>
        );
    }

    const primary = primaryTotal(data.recurring);
    const money = (value: string | undefined) =>
        value === undefined
            ? t('page.subscriptions.runs.kpi.empty')
            : formatCurrencyByRegionalSettings(value, {
                  currency: primary?.currency,
              });

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="subscription-mrr-kpis"
        >
            <div data-testid="kpi-mrr">
                <KpiCard
                    title={t('page.subscriptions.runs.kpi.mrr')}
                    icon={TrendingUp}
                    iconColor="text-success"
                    formattedValue={money(primary?.mrr)}
                >
                    <OtherCurrencies
                        totals={data.recurring}
                        primary={primary}
                        field="mrr"
                    />
                </KpiCard>
            </div>
            <div data-testid="kpi-arr">
                <KpiCard
                    title={t('page.subscriptions.runs.kpi.arr')}
                    icon={ChartLine}
                    iconColor="text-info"
                    formattedValue={money(primary?.arr)}
                >
                    <OtherCurrencies
                        totals={data.recurring}
                        primary={primary}
                        field="arr"
                    />
                </KpiCard>
            </div>
            <div data-testid="kpi-churn">
                <KpiCard
                    title={t('page.subscriptions.runs.kpi.churn')}
                    icon={UserMinus}
                    iconColor="text-warning"
                    formattedValue={`${formatNumberByRegionalSettings(data.churn.rate_percent)}%`}
                />
            </div>
            <div data-testid="kpi-subscribers">
                <KpiCard
                    title={t('page.subscriptions.runs.kpi.subscribers')}
                    icon={Users}
                    iconColor="text-success"
                    formattedValue={formatNumberByRegionalSettings(
                        data.revenue_subscribers,
                    )}
                />
            </div>
        </div>
    );
}
