import { EntityTypeLabel } from '@/components/common/EntityTypeLabel';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { StaleEntity } from '@/hooks/usePipelineDashboard';
import { formatNumber } from '@/utils/formatters';
import { formatDistanceToNow, parseISO } from 'date-fns';

const STALE_ENTITY_SKELETON_ROWS = [1, 2, 3] as const;

interface StaleEntitiesTableProps {
    readonly data: StaleEntity[];
    readonly isLoading: boolean;
    readonly staleDaysThreshold: number;
}

export function StaleEntitiesTable({
    data,
    isLoading,
    staleDaysThreshold,
}: StaleEntitiesTableProps) {
    const { t } = useTranslation();
    const loadingLabel = useTranslatableText({
        key: 'common.loading',
        fallback: 'Loading...',
    });
    const staleEntitiesLabel = useTranslatableText({
        key: 'pipelineDashboard.staleEntities',
        fallback: 'Stale Entities',
    });
    const detectedLabel = useTranslatableText({
        key: 'pipelineDashboard.detected',
        fallback: 'detected',
    });
    const noStaleLabel = useTranslatableText({
        key: 'pipelineDashboard.noStaleEntities',
        fallback: 'No stale entities found.',
    });
    const smoothLabel = useTranslatableText({
        key: 'pipelineDashboard.allMovingSmoothly',
        fallback: 'Everything is moving smoothly through the pipeline.',
    });
    const typeLabel = useTranslatableText({
        key: 'pipelineDashboard.type',
        fallback: 'Type',
    });
    const entityLabel = useTranslatableText({
        key: 'pipelineDashboard.entity',
        fallback: 'Entity',
    });
    const currentStateLabel = useTranslatableText({
        key: 'pipelineDashboard.currentState',
        fallback: 'Current State',
    });
    const lastTransitionLabel = useTranslatableText({
        key: 'pipelineDashboard.lastTransition',
        fallback: 'Last Transition',
    });
    const daysStaleLabel = useTranslatableText({
        key: 'pipelineDashboard.daysStale',
        fallback: 'Days Stale',
    });
    const byLabel = useTranslatableText({
        key: 'pipelineDashboard.by',
        fallback: 'by',
    });
    const staleDescriptionKey = 'pipelineDashboard.staleDescription';
    const staleDescriptionTranslated = t(staleDescriptionKey, {
        days: String(staleDaysThreshold),
    });
    const staleDescriptionText =
        staleDescriptionTranslated === staleDescriptionKey
            ? `Entities stuck in intermediate states for more than ${staleDaysThreshold} days`
            : staleDescriptionTranslated;

    if (isLoading) {
        return (
            <Card className="flex h-full flex-col" aria-label={loadingLabel}>
                <CardHeader>
                    <Skeleton className="h-5 w-40" />
                    <Skeleton className="mt-1 h-4 w-64" />
                </CardHeader>
                <CardContent>
                    <div className="space-y-3">
                        {STALE_ENTITY_SKELETON_ROWS.map((rowNumber) => (
                            <Skeleton
                                key={`stale-entity-skeleton-${rowNumber}`}
                                className="h-11 w-full rounded-lg"
                            />
                        ))}
                    </div>
                </CardContent>
            </Card>
        );
    }

    return (
        <Card className="flex h-full flex-col">
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="space-y-1">
                        <CardTitle className="text-base font-semibold">
                            {staleEntitiesLabel}
                        </CardTitle>
                        <CardDescription>
                            {staleDescriptionText}
                        </CardDescription>
                    </div>
                    <Badge
                        variant="warning"
                        className="font-normal tabular-nums"
                    >
                        {data.length}
                        {data.length === 50 ? '+' : ''} {detectedLabel}
                    </Badge>
                </div>
            </CardHeader>
            <CardContent>
                {data.length === 0 ? (
                    <div className="flex flex-col items-center justify-center p-8 text-center text-muted-foreground">
                        <p className="font-medium text-foreground">
                            {noStaleLabel}
                        </p>
                        <p className="mt-1 text-sm">{smoothLabel}</p>
                    </div>
                ) : (
                    <Table edgeFade={false} className="min-w-[640px]">
                        <TableHeader className="[&_th]:text-muted-foreground">
                            <TableRow>
                                <TableHead>{typeLabel}</TableHead>
                                <TableHead>{entityLabel}</TableHead>
                                <TableHead>{currentStateLabel}</TableHead>
                                <TableHead>{lastTransitionLabel}</TableHead>
                                <TableHead className="text-right">
                                    {daysStaleLabel}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {data.map((entity) => (
                                <TableRow key={entity.id}>
                                    <TableCell className="text-xs font-medium text-muted-foreground">
                                        <EntityTypeLabel
                                            entityType={entity.entity_type}
                                        />
                                    </TableCell>
                                    <TableCell className="font-medium">
                                        {entity.entity_name}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant="outline"
                                            className="gap-1.5 font-normal"
                                        >
                                            <span
                                                className="size-2 rounded-full"
                                                style={{
                                                    backgroundColor:
                                                        entity.current_state
                                                            .color,
                                                }}
                                                aria-hidden="true"
                                            />
                                            {entity.current_state.name}
                                        </Badge>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-col">
                                            <span
                                                className="text-sm"
                                                title={
                                                    entity.last_transitioned_at
                                                }
                                            >
                                                {formatDistanceToNow(
                                                    parseISO(
                                                        entity.last_transitioned_at,
                                                    ),
                                                    { addSuffix: true },
                                                )}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {byLabel}{' '}
                                                {entity.last_transitioned_by}
                                            </span>
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-right font-semibold text-warning tabular-nums">
                                        {formatNumber(entity.days_in_state, {
                                            maximumFractionDigits: 0,
                                        })}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}
