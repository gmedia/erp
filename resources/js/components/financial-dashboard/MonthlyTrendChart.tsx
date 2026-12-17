import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { cn, formatCurrency } from '@/lib/utils';
import { formatCompactNumber, formatMonthShort } from '@/utils/formatters';
import { ChartColumn } from 'lucide-react';
import { memo } from 'react';
import { barHeightPx, trendMaxAbs } from './monthlyTrendFormat';

export interface MonthlyTrendItem {
    month: number;
    label: string;
    revenue: number;
    expenses: number;
    net_income: number;
}

interface MonthlyTrendChartProps {
    readonly data?: MonthlyTrendItem[];
    readonly isLoading: boolean;
}

const PLACEHOLDER_BARS = [
    { month: 1, height: 40 },
    { month: 2, height: 70 },
    { month: 3, height: 55 },
    { month: 4, height: 85 },
    { month: 5, height: 60 },
    { month: 6, height: 75 },
    { month: 7, height: 50 },
    { month: 8, height: 90 },
    { month: 9, height: 65 },
    { month: 10, height: 80 },
    { month: 11, height: 45 },
    { month: 12, height: 70 },
] as const;

function netIncomeColorClass(value: number): string {
    if (value > 0) return 'text-success';
    if (value < 0) return 'text-destructive-foreground';
    return 'text-muted-foreground';
}

/** Bulan tanpa data dikosongkan agar tidak muncul "0" tanpa satuan. */
function trendAmountLabel(value: number): string {
    return value === 0 ? '' : formatCompactNumber(value);
}

export const MonthlyTrendChart = memo<MonthlyTrendChartProps>(
    function MonthlyTrendChart({ data, isLoading }) {
        const { t } = useTranslation();

        if (isLoading) {
            return (
                <Card className="flex h-[400px] w-full items-center justify-center">
                    <div className="flex flex-col items-center space-y-4">
                        <div className="flex h-40 items-end space-x-2 opacity-20">
                            {PLACEHOLDER_BARS.map(({ month, height }) => (
                                <div
                                    key={`trend-placeholder-${month}`}
                                    className="flex w-8 items-end space-x-0.5"
                                >
                                    <div
                                        className="w-3.5 animate-pulse rounded-t bg-muted-foreground"
                                        style={{ height: `${height}%` }}
                                    ></div>
                                    <div
                                        className="w-3.5 animate-pulse rounded-t bg-muted-foreground"
                                        style={{ height: `${height * 0.7}%` }}
                                    ></div>
                                </div>
                            ))}
                        </div>
                        <div className="text-sm text-muted-foreground">
                            {t('financialDashboard.loading_trends')}
                        </div>
                    </div>
                </Card>
            );
        }

        if (!data || data.length === 0) {
            return (
                <Card className="flex h-[400px] w-full flex-col items-center justify-center p-6 text-center text-muted-foreground">
                    <div className="mb-4 rounded-full bg-muted p-4">
                        <ChartColumn className="h-8 w-8 opacity-50" />
                    </div>
                    {t('financialDashboard.no_trends')}
                </Card>
            );
        }

        const maxAbs = trendMaxAbs(data);

        return (
            <Card className="w-full">
                <CardHeader className="pb-2">
                    <div className="flex items-center justify-between">
                        <CardTitle className="text-base font-semibold">
                            {t('financialDashboard.revenue_vs_expenses')}
                        </CardTitle>
                        <div className="flex items-center space-x-4 text-sm">
                            <div className="flex items-center space-x-2">
                                <div className="h-3 w-3 rounded-full bg-chart-1"></div>
                                <span className="text-muted-foreground">
                                    {t('financialDashboard.revenue')}
                                </span>
                            </div>
                            <div className="flex items-center space-x-2">
                                <div className="h-3 w-3 rounded-full bg-chart-expense"></div>
                                <span className="text-muted-foreground">
                                    {t('financialDashboard.expenses')}
                                </span>
                            </div>
                        </div>
                    </div>
                </CardHeader>
                <CardContent className="pb-4">
                    <div className="overflow-x-auto">
                        <div className="flex min-w-max items-end justify-between space-x-4 px-2">
                            {data.map((item) => {
                                const revenueHeight = barHeightPx(
                                    item.revenue,
                                    maxAbs,
                                );
                                const expensesHeight = barHeightPx(
                                    item.expenses,
                                    maxAbs,
                                );
                                const netIncomeColor = netIncomeColorClass(
                                    item.net_income,
                                );

                                return (
                                    <div
                                        key={item.month}
                                        className="flex w-16 flex-col items-center space-y-2"
                                    >
                                        <div className="flex h-[160px] items-end space-x-1">
                                            <div
                                                className={`group relative w-6 rounded-t transition-all hover:opacity-80 ${item.revenue < 0 ? 'bg-destructive-foreground' : 'bg-chart-1'}`}
                                                style={{
                                                    height: `${revenueHeight}px`,
                                                }}
                                                title={t(
                                                    'financialDashboard.revenue_tooltip',
                                                    {
                                                        value: formatCurrency(
                                                            item.revenue,
                                                        ),
                                                    },
                                                )}
                                            >
                                                <div className="absolute -top-8 left-1/2 hidden -translate-x-1/2 rounded bg-foreground px-2 py-1 text-xs whitespace-nowrap text-background group-hover:block">
                                                    {formatCurrency(
                                                        item.revenue,
                                                    )}
                                                </div>
                                            </div>
                                            <div
                                                className={cn(
                                                    'group relative w-6 rounded-t bg-chart-expense',
                                                    'transition-all hover:opacity-80',
                                                )}
                                                style={{
                                                    height: `${expensesHeight}px`,
                                                }}
                                                title={t(
                                                    'financialDashboard.expenses_tooltip',
                                                    {
                                                        value: formatCurrency(
                                                            item.expenses,
                                                        ),
                                                    },
                                                )}
                                            >
                                                <div className="absolute -top-8 left-1/2 hidden -translate-x-1/2 rounded bg-foreground px-2 py-1 text-xs whitespace-nowrap text-background group-hover:block">
                                                    {formatCurrency(
                                                        item.expenses,
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                        <div className="flex flex-col items-center space-y-1">
                                            <span className="text-xs font-medium text-muted-foreground">
                                                {formatMonthShort(item.month)}
                                            </span>
                                            <span
                                                className={cn(
                                                    'min-h-4 text-xs font-semibold',
                                                    item.revenue < 0
                                                        ? 'text-destructive-foreground'
                                                        : 'text-chart-1',
                                                )}
                                            >
                                                {trendAmountLabel(item.revenue)}
                                            </span>
                                            <span className="min-h-4 text-xs font-semibold text-chart-expense">
                                                {trendAmountLabel(
                                                    item.expenses,
                                                )}
                                            </span>
                                            <span
                                                className={`min-h-4 text-xs ${netIncomeColor}`}
                                                title={t(
                                                    'financialDashboard.net_income_tooltip',
                                                    {
                                                        value: formatCurrency(
                                                            item.net_income,
                                                        ),
                                                    },
                                                )}
                                            >
                                                {trendAmountLabel(
                                                    item.net_income,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </CardContent>
            </Card>
        );
    },
);
