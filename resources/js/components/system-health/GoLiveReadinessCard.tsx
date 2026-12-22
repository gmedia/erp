import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import type { UseQueryResult } from '@tanstack/react-query';
import { ArrowRight } from 'lucide-react';
import { Link } from 'react-router-dom';
import type {
    GoLiveReadinessCheck,
    GoLiveReadinessCheckStatus,
    GoLiveReadinessData,
    GoLiveReadinessOverallStatus,
} from './useGoLiveReadiness';

const OVERALL_BADGE_VARIANT: Record<
    GoLiveReadinessOverallStatus,
    BadgeVariant
> = {
    ready: 'success',
    attention: 'warning',
    blocked: 'destructive-soft',
};

const CHECK_BADGE_VARIANT: Record<GoLiveReadinessCheckStatus, BadgeVariant> = {
    ok: 'success',
    warning: 'warning',
    failed: 'destructive-soft',
};

function stringifyParams(
    params: Record<string, string | number>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(params).map(([key, value]) => [key, String(value)]),
    );
}

type Translate = (key: string, params?: Record<string, string>) => string;

function translateTokenList(
    value: string,
    prefix: string,
    t: Translate,
): string {
    return value
        .split(',')
        .map((token) => token.trim())
        .filter((token) => token.length > 0)
        .map((token) => {
            const key = `${prefix}${token}`;
            const translated = t(key);

            return translated === key ? token : translated;
        })
        .join(', ');
}

function formatDetailParams(
    check: GoLiveReadinessCheck,
    t: Translate,
): Record<string, string> {
    const params = stringifyParams(check.detail_params);
    const { fields, checks } = check.detail_params;

    if (check.code === 'company_profile' && typeof fields === 'string') {
        params.fields = translateTokenList(
            fields,
            'system_health.readiness.fields.',
            t,
        );
    }

    if (check.code === 'operational_health' && typeof checks === 'string') {
        params.checks = translateTokenList(
            checks,
            'system_health.components.',
            t,
        );
    }

    return params;
}

export default function GoLiveReadinessCard({
    readiness,
}: Readonly<{ readiness: UseQueryResult<GoLiveReadinessData> }>) {
    const { t } = useTranslation();
    const data = readiness.data;
    const overallVariant: BadgeVariant = data
        ? OVERALL_BADGE_VARIANT[data.overall_status]
        : 'neutral';
    const overallLabel = data
        ? t(`system_health.readiness.overall.${data.overall_status}`)
        : readiness.isError
          ? t('system_health.readiness.load_failed')
          : t('system_health.readiness.loading');

    return (
        <Card
            className="gap-3 bg-card p-5"
            data-testid="system-health-readiness"
        >
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2 p-0">
                <div className="min-w-0 space-y-1">
                    <CardTitle className="text-base font-semibold">
                        {t('system_health.readiness.title')}
                    </CardTitle>
                    <p className="text-sm text-muted-foreground">
                        {t('system_health.readiness.description')}
                    </p>
                </div>
                <Badge
                    variant={overallVariant}
                    data-testid="system-health-readiness-overall"
                >
                    {overallLabel}
                </Badge>
            </CardHeader>
            <CardContent className="space-y-4 p-0">
                {readiness.isLoading ? (
                    <p className="text-sm text-muted-foreground">
                        {t('system_health.readiness.loading')}
                    </p>
                ) : readiness.isError ? (
                    <div className="flex flex-wrap items-center gap-3">
                        <p className="text-sm text-destructive-foreground">
                            {t('system_health.readiness.load_failed')}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => void readiness.refetch()}
                            data-testid="system-health-readiness-retry"
                        >
                            {t('system_health.readiness.retry')}
                        </Button>
                    </div>
                ) : data ? (
                    <>
                        <div className="space-y-1">
                            <p
                                className="text-3xl font-semibold tabular-nums"
                                data-testid="system-health-readiness-score"
                            >
                                {data.score}
                                <span className="text-base font-normal text-muted-foreground">
                                    {' / '}
                                    {data.max_score}
                                </span>
                            </p>
                            <p className="text-sm text-muted-foreground tabular-nums">
                                {t('system_health.readiness.score', {
                                    score: String(data.score),
                                    max: String(data.max_score),
                                })}
                            </p>
                        </div>
                        <ul className="divide-y divide-border">
                            {data.checks.map((check) => (
                                <li
                                    key={check.code}
                                    className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between sm:gap-4"
                                    data-testid="system-health-readiness-check"
                                    data-code={check.code}
                                >
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Badge
                                                variant={
                                                    CHECK_BADGE_VARIANT[
                                                        check.status
                                                    ]
                                                }
                                            >
                                                {t(
                                                    `system_health.status.${check.status}`,
                                                )}
                                            </Badge>
                                            <span className="font-medium">
                                                {t(check.title_key)}
                                            </span>
                                            <Badge variant="neutral">
                                                {t(
                                                    `system_health.readiness.scope.${check.scope}`,
                                                )}
                                            </Badge>
                                        </div>
                                        <p className="text-sm break-words text-muted-foreground">
                                            {t(
                                                check.detail_key,
                                                formatDetailParams(check, t),
                                            )}
                                        </p>
                                    </div>
                                    <Button
                                        asChild
                                        variant="secondary"
                                        size="sm"
                                        className="shrink-0 gap-1.5 self-start"
                                    >
                                        <Link
                                            to={check.action_url}
                                            data-testid="system-health-readiness-action"
                                        >
                                            {t('system_health.readiness.open')}
                                            <ArrowRight className="size-3.5" />
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </>
                ) : null}
            </CardContent>
        </Card>
    );
}
