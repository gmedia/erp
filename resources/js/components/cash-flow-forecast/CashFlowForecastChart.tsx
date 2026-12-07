'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { type ForecastBucket } from '@/types/cash-flow-forecast';
import { formatCompactNumber, formatCurrency } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';

const COLUMN_WIDTH = 56;
const PLOT_HEIGHT = 140;
const PAD_Y = 12;

function numeric(value: string): number {
    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
}

/** Skala vertikal mengikuti rentang data; garis nol hanya dimasukkan bila saldo menyentuh/di bawah nol. */
function balanceScale(values: number[]): { min: number; max: number } {
    const low = Math.min(...values);
    const high = Math.max(...values);
    const span = high - low || Math.abs(high) || 1;
    const padding = span * 0.15;
    return { min: low - padding, max: high + padding };
}

function BalanceTrend({ buckets }: Readonly<{ buckets: ForecastBucket[] }>) {
    const closings = buckets.map((bucket) => numeric(bucket.closing_balance));
    const { min, max } = balanceScale(closings);
    const usable = PLOT_HEIGHT - PAD_Y * 2;
    const toY = (value: number) =>
        PAD_Y + (1 - (value - min) / (max - min)) * usable;
    const width = buckets.length * COLUMN_WIDTH;
    const points = closings.map(
        (value, index) =>
            `${index * COLUMN_WIDTH + COLUMN_WIDTH / 2},${toY(value)}`,
    );

    return (
        <svg
            role="img"
            aria-label="balance-trend"
            data-testid="cash-balance-trend"
            width={width}
            height={PLOT_HEIGHT}
            viewBox={`0 0 ${width} ${PLOT_HEIGHT}`}
            className="block"
        >
            {min < 0 && max > 0 ? (
                <line
                    x1={0}
                    x2={width}
                    y1={toY(0)}
                    y2={toY(0)}
                    className="stroke-border"
                    strokeDasharray="4 4"
                />
            ) : null}
            <polyline
                points={points.join(' ')}
                className="fill-none stroke-chart-2"
                strokeWidth={2}
                strokeLinejoin="round"
            />
            {buckets.map((bucket, index) => {
                const value = closings[index] ?? 0;

                return (
                    <circle
                        key={bucket.label}
                        cx={index * COLUMN_WIDTH + COLUMN_WIDTH / 2}
                        cy={toY(value)}
                        r={4}
                        className={
                            bucket.is_shortfall
                                ? 'fill-destructive-foreground'
                                : 'fill-chart-2'
                        }
                    >
                        <title>{`${bucket.label}: ${formatCurrency(bucket.closing_balance)}`}</title>
                    </circle>
                );
            })}
        </svg>
    );
}

function FlowBars({ buckets }: Readonly<{ buckets: ForecastBucket[] }>) {
    const peak = Math.max(
        1,
        ...buckets.flatMap((bucket) => [
            numeric(bucket.inflows),
            numeric(bucket.outflows),
        ]),
    );
    const barHeight = (value: string) =>
        Math.max(
            numeric(value) > 0 ? 2 : 0,
            (numeric(value) / peak) * PLOT_HEIGHT,
        );

    return (
        <div
            data-testid="cash-flow-bars"
            className="flex items-end"
            style={{
                width: buckets.length * COLUMN_WIDTH,
                height: PLOT_HEIGHT,
            }}
        >
            {buckets.map((bucket) => (
                <div
                    key={bucket.label}
                    className="flex items-end justify-center gap-1"
                    style={{ width: COLUMN_WIDTH }}
                >
                    <div
                        className="w-3.5 rounded-t bg-chart-1"
                        style={{ height: barHeight(bucket.inflows) }}
                        title={formatCurrency(bucket.inflows)}
                    />
                    <div
                        className="w-3.5 rounded-t bg-chart-expense"
                        style={{ height: barHeight(bucket.outflows) }}
                        title={formatCurrency(bucket.outflows)}
                    />
                </div>
            ))}
        </div>
    );
}

function BucketLabels({ buckets }: Readonly<{ buckets: ForecastBucket[] }>) {
    return (
        <div
            className="flex text-xs text-muted-foreground"
            style={{ width: buckets.length * COLUMN_WIDTH }}
        >
            {buckets.map((bucket) => (
                <span
                    key={bucket.label}
                    className="text-center tabular-nums"
                    style={{ width: COLUMN_WIDTH }}
                >
                    {bucket.label}
                </span>
            ))}
        </div>
    );
}

function Legend({
    color,
    children,
}: Readonly<{ color: string; children: React.ReactNode }>) {
    return (
        <span className="flex items-center gap-1.5 text-sm text-muted-foreground">
            <span className={`h-3 w-3 rounded-full ${color}`} />
            {children}
        </span>
    );
}

/** Grafik tren saldo kas dan arus masuk/keluar per bucket (CSS + SVG, tanpa library chart baru). */
export function CashFlowForecastChart({
    buckets,
}: Readonly<{ buckets: ForecastBucket[] }>) {
    const { t } = useTranslation();
    const closings = buckets.map((bucket) => numeric(bucket.closing_balance));

    return (
        <div className="grid grid-cols-1 gap-3 xl:grid-cols-2">
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="flex flex-wrap items-center justify-between gap-2">
                        <TranslatedText
                            k="cash_flow_forecast.chart.balance_title"
                            fallback="Cash balance trend"
                        />
                        <span className="flex items-center gap-3">
                            <Legend color="bg-chart-2">
                                <TranslatedText
                                    k="cash_flow_forecast.chart.closing_balance"
                                    fallback="Closing balance"
                                />
                            </Legend>
                            <Legend color="bg-destructive-foreground">
                                <TranslatedText
                                    k="cash_flow_forecast.chart.shortfall"
                                    fallback="Shortfall"
                                />
                            </Legend>
                        </span>
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-1 pb-4">
                    <div className="overflow-x-auto">
                        <BalanceTrend buckets={buckets} />
                        <BucketLabels buckets={buckets} />
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {translateOr(
                            t,
                            'cash_flow_forecast.chart.range',
                            'Range {min} to {max}',
                            {
                                min: formatCompactNumber(Math.min(...closings)),
                                max: formatCompactNumber(Math.max(...closings)),
                            },
                        )}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="flex flex-wrap items-center justify-between gap-2">
                        <TranslatedText
                            k="cash_flow_forecast.chart.flow_title"
                            fallback="Cash in and cash out per period"
                        />
                        <span className="flex items-center gap-3">
                            <Legend color="bg-chart-1">
                                <TranslatedText
                                    k="cash_flow_forecast.direction.inflow"
                                    fallback="Cash in"
                                />
                            </Legend>
                            <Legend color="bg-chart-expense">
                                <TranslatedText
                                    k="cash_flow_forecast.direction.outflow"
                                    fallback="Cash out"
                                />
                            </Legend>
                        </span>
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-1 pb-4">
                    <div className="overflow-x-auto">
                        <FlowBars buckets={buckets} />
                        <BucketLabels buckets={buckets} />
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
