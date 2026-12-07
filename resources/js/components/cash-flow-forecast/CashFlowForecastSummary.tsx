'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { PageBanner } from '@/components/common/PageBanner';
import { TranslatedText } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';
import { type CashFlowForecast } from '@/types/cash-flow-forecast';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import {
    ArrowDownToLine,
    ArrowUpFromLine,
    Flag,
    Wallet,
    type LucideIcon,
} from 'lucide-react';

const MUTED_ICON = 'text-muted-foreground';

/** Penjumlahan tampilan saja (angka resmi dihitung backend dengan BCMath). */
function sum(values: string[]): number {
    return values.reduce((total, value) => total + Number(value), 0);
}

export function CashFlowForecastSummary({
    forecast,
}: Readonly<{ forecast: CashFlowForecast }>) {
    const { t } = useTranslation();
    const { buckets, shortfall_alerts: alerts } = forecast;
    const closing =
        buckets.at(-1)?.closing_balance ?? forecast.opening_cash_balance;
    const first = alerts[0];

    const cards: Array<{
        key: string;
        title: string;
        icon: LucideIcon;
        value: string | number;
        valueClassName?: string;
    }> = [
        {
            key: 'opening',
            title: translateOr(
                t,
                'cash_flow_forecast.kpi.opening',
                'Opening cash balance',
            ),
            icon: Wallet,
            value: forecast.opening_cash_balance,
        },
        {
            key: 'inflows',
            title: translateOr(
                t,
                'cash_flow_forecast.kpi.inflows',
                'Projected cash in',
            ),
            icon: ArrowDownToLine,
            value: sum(buckets.map((bucket) => bucket.inflows)),
        },
        {
            key: 'outflows',
            title: translateOr(
                t,
                'cash_flow_forecast.kpi.outflows',
                'Projected cash out',
            ),
            icon: ArrowUpFromLine,
            value: sum(buckets.map((bucket) => bucket.outflows)),
        },
        {
            key: 'closing',
            title: translateOr(
                t,
                'cash_flow_forecast.kpi.closing',
                'Projected closing balance',
            ),
            icon: Flag,
            value: closing,
            valueClassName:
                Number(closing) < 0 ? 'text-destructive-foreground' : undefined,
        },
    ];

    return (
        <>
            {first ? (
                <PageBanner
                    tone="destructive"
                    title={
                        <span data-testid="shortfall-banner">
                            {translateOr(
                                t,
                                'cash_flow_forecast.banner.title',
                                '{count} period(s) fall below the minimum cash threshold',
                                { count: String(alerts.length) },
                            )}
                        </span>
                    }
                >
                    {translateOr(
                        t,
                        'cash_flow_forecast.banner.detail',
                        'The first shortfall is on {label} ({start}): closing balance {balance}.',
                        {
                            label: first.label,
                            start: formatDate(first.period_start),
                            balance: formatCurrency(first.closing_balance),
                        },
                    )}
                </PageBanner>
            ) : null}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {cards.map((card) => (
                    <KpiCard
                        key={card.key}
                        title={card.title}
                        icon={card.icon}
                        formattedValue={formatCurrency(card.value)}
                        iconColor={MUTED_ICON}
                        valueClassName={card.valueClassName}
                    />
                ))}
            </div>
            <p className="text-xs text-muted-foreground">
                <TranslatedText
                    k="cash_flow_forecast.as_of"
                    fallback="Projection as of"
                />{' '}
                {formatDate(forecast.as_of_date)}
            </p>
        </>
    );
}
