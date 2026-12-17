import { useTranslatableText } from '@/components/common/TranslatedText';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { StateSummary } from '@/hooks/usePipelineDashboard';

import { PipelineStateLabel } from './PipelineStateLabel';

const LOADING_CARD_KEYS = ['state-1', 'state-2', 'state-3', 'state-4'] as const;

interface StateSummaryCardsProps {
    data: StateSummary[];
    isLoading: boolean;
}

export function StateSummaryCards({
    data,
    isLoading,
}: Readonly<StateSummaryCardsProps>) {
    const { t } = useTranslation();
    const loadingStateLabel = useTranslatableText({
        key: 'pipelineDashboard.loadingState',
        fallback: 'Loading State...',
    });
    const noStateDataLabel = useTranslatableText({
        key: 'pipelineDashboard.noStateData',
        fallback: 'No state data available for the selected pipeline.',
    });
    const noEntitiesYetLabel = useTranslatableText({
        key: 'pipelineDashboard.noEntitiesYet',
        fallback: 'No entities in any state yet',
    });
    const stateAppearsLabel = useTranslatableText({
        key: 'pipelineDashboard.stateAppears',
        fallback:
            'State distribution appears once records enter these pipelines.',
    });

    if (isLoading) {
        return (
            <div
                className="grid grid-cols-2 gap-4 lg:grid-cols-4"
                aria-label={loadingStateLabel}
            >
                {LOADING_CARD_KEYS.map((key) => (
                    <Skeleton key={key} className="h-32 w-full rounded-xl" />
                ))}
            </div>
        );
    }

    if (!data || data.length === 0) {
        return (
            <div className="w-full rounded-xl bg-card p-8 text-center text-muted-foreground">
                {noStateDataLabel}
            </div>
        );
    }

    const totalEntities = data.reduce((sum, state) => sum + state.count, 0);
    if (totalEntities === 0) {
        return (
            <div className="w-full rounded-xl bg-card p-8 text-center text-muted-foreground">
                <p className="font-medium text-foreground">
                    {noEntitiesYetLabel}
                </p>
                <p className="mt-1 text-sm">{stateAppearsLabel}</p>
            </div>
        );
    }

    const groups = new Map<
        string,
        { pipelineName: string | null; states: StateSummary[] }
    >();
    for (const state of data) {
        const key = state.pipeline_id ? String(state.pipeline_id) : 'all';
        const group = groups.get(key) ?? {
            pipelineName: state.pipeline_name ?? null,
            states: [],
        };
        group.states.push(state);
        groups.set(key, group);
    }
    const showGroupHeading = groups.size > 1;

    // Grup yang seluruh kartunya 0 tidak ditampilkan (W5-12); bila semua grup
    // kosong, tampilkan empty state di bawah.
    const visibleGroups = Array.from(groups.entries()).filter(([, group]) =>
        group.states.some((state) => state.count > 0),
    );

    if (visibleGroups.length === 0) {
        return (
            <div className="w-full rounded-xl bg-card p-8 text-center text-muted-foreground">
                <p className="font-medium text-foreground">
                    {noEntitiesYetLabel}
                </p>
                <p className="mt-1 text-sm">{stateAppearsLabel}</p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-4">
            {visibleGroups.map(([key, group]) => (
                <div key={key} className="flex flex-col gap-2">
                    {showGroupHeading && group.pipelineName ? (
                        <h2 className="text-base font-semibold text-foreground">
                            {group.pipelineName}
                        </h2>
                    ) : null}
                    <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                        {group.states.map((state) => (
                            <Card
                                key={state.state_id}
                                className="gap-0 overflow-hidden py-0"
                            >
                                <CardHeader className="flex flex-row items-center justify-between pt-4 pb-2">
                                    <CardTitle className="flex min-w-0 items-center gap-2 text-sm font-medium text-muted-foreground">
                                        <span
                                            className="size-2.5 shrink-0 rounded-full ring-1 ring-border"
                                            style={{
                                                backgroundColor: state.color,
                                            }}
                                            aria-hidden="true"
                                        />
                                        <span
                                            className="line-clamp-2 min-w-0 break-words"
                                            title={state.name}
                                        >
                                            <PipelineStateLabel
                                                name={state.name}
                                                code={state.code}
                                            />
                                        </span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="pb-5">
                                    <div className="text-3xl font-semibold tabular-nums">
                                        {state.count}
                                    </div>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {t('pipelineDashboard.entitiesInState')}
                                    </p>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                </div>
            ))}
        </div>
    );
}
