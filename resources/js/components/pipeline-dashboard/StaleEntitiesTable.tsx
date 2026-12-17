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
import { formatDistanceToNow, isValid, parseISO } from 'date-fns';
import { id as idLocale } from 'date-fns/locale';

import { PipelineStateLabel } from './PipelineStateLabel';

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
    const { t, locale } = useTranslation();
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

    const relativeTime = (isoDate: string) => {
        const date = parseISO(isoDate);

        if (!isValid(date)) {
            return '-';
        }

        return formatDistanceToNow(date, {
            addSuffix: true,
            locale: locale === 'id' ? idLocale : undefined,
        });
    };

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
                    <>
                        <div className="hidden md:block">
                            <Table edgeFade={false} className="min-w-[640px]">
                                <TableHeader className="[&_th]:text-muted-foreground">
                                    <TableRow>
                                        <TableHead>{typeLabel}</TableHead>
                                        <TableHead>{entityLabel}</TableHead>
                                        <TableHead>
                                            {currentStateLabel}
                                        </TableHead>
                                        <TableHead>
                                            {lastTransitionLabel}
                                        </TableHead>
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
                                                    entityType={
                                                        entity.entity_type
                                                    }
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
                                                                entity
                                                                    .current_state
                                                                    .color,
                                                        }}
                                                        aria-hidden="true"
                                                    />
                                                    <PipelineStateLabel
                                                        name={
                                                            entity.current_state
                                                                .name
                                                        }
                                                        code={
                                                            entity.current_state
                                                                .code
                                                        }
                                                    />
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex flex-col gap-0.5">
                                                    <span
                                                        className="text-sm"
                                                        title={
                                                            entity.last_transitioned_at
                                                        }
                                                    >
                                                        {relativeTime(
                                                            entity.last_transitioned_at,
                                                        )}
                                                    </span>{' '}
                                                    <span className="block text-xs text-muted-foreground">
                                                        {byLabel}{' '}
                                                        {
                                                            entity.last_transitioned_by
                                                        }
                                                    </span>
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-right font-semibold text-warning tabular-nums">
                                                {formatNumber(
                                                    entity.days_in_state,
                                                    {
                                                        maximumFractionDigits: 0,
                                                    },
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="flex flex-col gap-3 md:hidden">
                            {data.map((entity) => (
                                <article
                                    key={entity.id}
                                    className="flex flex-col gap-2 rounded-lg bg-background p-3"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="text-xs font-medium text-muted-foreground">
                                                <EntityTypeLabel
                                                    entityType={
                                                        entity.entity_type
                                                    }
                                                />
                                            </p>
                                            <p className="font-medium break-words">
                                                {entity.entity_name}
                                            </p>
                                        </div>
                                        <Badge
                                            variant="outline"
                                            className="max-w-full shrink-0 gap-1.5 font-normal whitespace-normal"
                                        >
                                            <span
                                                className="size-2 shrink-0 rounded-full"
                                                style={{
                                                    backgroundColor:
                                                        entity.current_state
                                                            .color,
                                                }}
                                                aria-hidden="true"
                                            />
                                            <PipelineStateLabel
                                                name={entity.current_state.name}
                                                code={entity.current_state.code}
                                            />
                                        </Badge>
                                    </div>
                                    <div className="flex items-end justify-between gap-3">
                                        <div className="flex min-w-0 flex-col gap-0.5">
                                            <span
                                                className="text-xs text-muted-foreground"
                                                title={
                                                    entity.last_transitioned_at
                                                }
                                            >
                                                {relativeTime(
                                                    entity.last_transitioned_at,
                                                )}
                                            </span>{' '}
                                            <span className="text-xs break-words text-muted-foreground">
                                                {byLabel}{' '}
                                                {entity.last_transitioned_by}
                                            </span>
                                        </div>
                                        <div className="flex shrink-0 flex-col items-end">
                                            <span className="text-lg font-semibold text-warning tabular-nums">
                                                {formatNumber(
                                                    entity.days_in_state,
                                                    {
                                                        maximumFractionDigits: 0,
                                                    },
                                                )}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {daysStaleLabel}
                                            </span>
                                        </div>
                                    </div>
                                </article>
                            ))}
                        </div>
                    </>
                )}
            </CardContent>
        </Card>
    );
}
