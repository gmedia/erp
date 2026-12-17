import { useTranslatableText } from '@/components/common/TranslatedText';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { StateSummary } from '@/hooks/usePipelineDashboard';

import { PipelineStateLabel } from './PipelineStateLabel';

interface StateDistributionChartProps {
    readonly data: StateSummary[];
    readonly isLoading: boolean;
}

export function StateDistributionChart({
    data,
    isLoading,
}: StateDistributionChartProps) {
    const { t } = useTranslation();
    const loadingChartLabel = useTranslatableText({
        key: 'pipelineDashboard.loadingChart',
        fallback: 'Loading Chart',
    });
    const stateDistributionLabel = useTranslatableText({
        key: 'pipelineDashboard.stateDistribution',
        fallback: 'State Distribution',
    });
    const entitiesMappedLabel = useTranslatableText({
        key: 'pipelineDashboard.entitiesMapped',
        fallback: 'Entities mapped by pipeline state',
    });
    const noEntitiesLabel = useTranslatableText({
        key: 'pipelineDashboard.noEntitiesFound',
        fallback: 'No entities found.',
    });
    const totalLabel = useTranslatableText({
        key: 'pipelineDashboard.total',
        fallback: 'Total',
    });
    const visualBreakdownText = (count: number) => {
        const key = 'pipelineDashboard.visualBreakdown';
        const translated = t(key, { count: String(count) });
        return translated === key
            ? `Visual breakdown of ${count} entities`
            : translated;
    };

    if (isLoading) {
        return (
            <Card
                className="flex h-full min-h-[320px] flex-col"
                aria-label={loadingChartLabel}
            >
                <CardHeader className="pb-2">
                    <Skeleton className="h-5 w-40" />
                    <Skeleton className="mt-1 h-4 w-48" />
                </CardHeader>
                <CardContent className="flex flex-1 flex-col items-center justify-center gap-6 py-4">
                    <Skeleton className="size-36 rounded-full" />
                    <div className="flex w-full flex-col gap-2">
                        <Skeleton className="h-3 w-full" />
                        <Skeleton className="h-3 w-4/5" />
                        <Skeleton className="h-3 w-3/5" />
                    </div>
                </CardContent>
            </Card>
        );
    }

    const total = data.reduce((acc, curr) => acc + curr.count, 0);

    if (total === 0) {
        return (
            <Card className="flex h-full flex-col">
                <CardHeader className="pb-2">
                    <CardTitle className="text-base font-semibold">
                        {stateDistributionLabel}
                    </CardTitle>
                    <CardDescription>{entitiesMappedLabel}</CardDescription>
                </CardHeader>
                <CardContent className="flex h-[200px] items-center justify-center">
                    <p className="text-sm text-muted-foreground">
                        {noEntitiesLabel}
                    </p>
                </CardContent>
            </Card>
        );
    }

    // Generate conic gradient string for the donut chart
    let currentPercentage = 0;
    const gradientStops = data
        .filter((item) => item.count > 0)
        .map((item) => {
            const percentage = (item.count / total) * 100;
            const stop = `${item.color} ${currentPercentage}% ${currentPercentage + percentage}%`;
            currentPercentage += percentage;
            return stop;
        })
        .join(', ');

    return (
        <Card className="flex h-full flex-col overflow-hidden">
            <CardHeader className="pb-2">
                <CardTitle className="text-base font-semibold">
                    {stateDistributionLabel}
                </CardTitle>
                <CardDescription>{visualBreakdownText(total)}</CardDescription>
            </CardHeader>
            <CardContent className="flex flex-1 flex-col items-center gap-6 py-4">
                {/* CSS Donut Chart */}
                <div className="relative size-36 shrink-0">
                    <div
                        className="h-full w-full rounded-full"
                        style={{
                            background: `conic-gradient(${gradientStops})`,
                        }}
                    />
                    {/* Inner circle for donut hole */}
                    <div className="absolute inset-0 z-10 m-auto flex size-24 flex-col items-center justify-center rounded-full bg-card">
                        <span className="text-2xl font-semibold tabular-nums">
                            {total}
                        </span>
                        <span className="text-xs tracking-wide text-muted-foreground uppercase">
                            {totalLabel}
                        </span>
                    </div>
                </div>

                {/* Legend */}
                <ScrollArea className="w-full">
                    <div className="flex flex-col gap-1.5 pr-4">
                        {data
                            .filter((item) => item.count > 0)
                            .map((item) => (
                                <div
                                    key={item.state_id}
                                    className="flex items-center justify-between text-xs"
                                >
                                    <div className="flex min-w-0 items-center gap-2">
                                        <span
                                            className="size-2.5 shrink-0 rounded-full ring-1 ring-border"
                                            style={{
                                                backgroundColor: item.color,
                                            }}
                                        />
                                        <span
                                            className="truncate font-medium"
                                            title={item.name}
                                        >
                                            <PipelineStateLabel
                                                name={item.name}
                                                code={item.code}
                                            />
                                        </span>
                                    </div>
                                    <span className="ml-3 shrink-0 text-muted-foreground tabular-nums">
                                        {Math.round((item.count / total) * 100)}
                                        %
                                    </span>
                                </div>
                            ))}
                    </div>
                </ScrollArea>
            </CardContent>
        </Card>
    );
}
