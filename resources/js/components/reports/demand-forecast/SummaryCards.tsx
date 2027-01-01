import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { formatNumberByRegionalSettings } from '@/utils/number-format';

export type DemandForecastSummary = {
    as_of_date?: string;
    horizon_days?: number;
    lookback_days?: number;
    total_items?: number;
    reorder_items?: number;
    insufficient_history_items?: number;
    seasonal_items?: number;
    total_forecast_demand?: string;
    total_suggested_reorder_qty?: string;
    total_available_stock?: string;
};

type SummaryCardsProps = {
    summary?: Record<string, unknown>;
    isLoading: boolean;
};

function formatQty(value: unknown): string {
    return formatNumberByRegionalSettings(
        typeof value === 'string' || typeof value === 'number' ? value : 0,
        { minimumFractionDigits: 0, maximumFractionDigits: 2 },
    );
}

export function DemandForecastSummaryCards({
    summary,
    isLoading,
}: Readonly<SummaryCardsProps>) {
    const { t } = useTranslation();
    const data = (summary ?? {}) as DemandForecastSummary;

    return (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        {t('demand_forecast.summary.total_items')}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="text-2xl font-semibold tabular-nums">
                        {isLoading ? '-' : (data.total_items ?? 0)}
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {t('demand_forecast.summary.insufficient_history')}:{' '}
                        {isLoading
                            ? '-'
                            : (data.insufficient_history_items ?? 0)}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        {t('demand_forecast.summary.reorder_items')}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="text-2xl font-semibold tabular-nums">
                        {isLoading ? '-' : (data.reorder_items ?? 0)}
                    </div>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        {t('demand_forecast.summary.total_forecast_demand')}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="text-2xl font-semibold tabular-nums">
                        {isLoading
                            ? '-'
                            : formatQty(data.total_forecast_demand ?? 0)}
                    </div>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        {t(
                            'demand_forecast.summary.total_suggested_reorder_qty',
                        )}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <div className="text-2xl font-semibold tabular-nums">
                        {isLoading
                            ? '-'
                            : formatQty(data.total_suggested_reorder_qty ?? 0)}
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
