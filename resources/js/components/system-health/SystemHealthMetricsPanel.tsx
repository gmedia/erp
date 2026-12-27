import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/i18n-context';
import { Loader2, RefreshCw } from 'lucide-react';
import {
    clampPercent,
    formatMetricNumber,
    ratioQualityTone,
    toneTextClass,
    usageTone,
    type MetricTone,
} from './metrics-helpers';
import { useSystemHealthMetrics } from './useSystemHealthMetrics';

const KPI_TONES: Record<MetricTone, BadgeVariant> = {
    success: 'success',
    warning: 'warning',
    'destructive-soft': 'destructive-soft',
    outline: 'outline',
};

const KPI_TONE_LABEL_KEYS: Record<MetricTone, string> = {
    success: 'system_health.metrics.tone_good',
    warning: 'system_health.metrics.tone_warn',
    'destructive-soft': 'system_health.metrics.tone_high',
    outline: 'system_health.metrics.tone_na',
};

function MetricRow({
    label,
    value,
    mono = false,
}: Readonly<{ label: string; value: string; mono?: boolean }>) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="min-w-0 text-sm text-muted-foreground">{label}</dt>
            <dd
                className={`shrink-0 text-right font-medium text-foreground tabular-nums ${mono ? 'font-mono text-xs' : 'text-sm'}`}
            >
                {value}
            </dd>
        </div>
    );
}

export function SystemHealthMetricsPanel() {
    const { t, locale } = useTranslation();
    const query = useSystemHealthMetrics();
    const data = query.data;

    const num = (value: number | null | undefined, digits = 1) =>
        formatMetricNumber(value, locale, digits);
    const int = (value: number | null | undefined) =>
        formatMetricNumber(value, locale, 0);
    const pct = (value: number | null | undefined) =>
        value === null || value === undefined ? '-' : `${num(value)}%`;

    const formatDateTime = (iso: string | null | undefined) => {
        if (!iso) {
            return '-';
        }
        const d = new Date(iso);
        if (Number.isNaN(d.getTime())) {
            return '-';
        }

        return d.toLocaleString(locale === 'id' ? 'id-ID' : 'en-US');
    };

    const pendingTotal =
        data === undefined
            ? null
            : data.queues.queues.every((q) => q.pending === null)
              ? null
              : data.queues.queues.reduce(
                    (sum, q) => sum + (q.pending ?? 0),
                    0,
                );

    const failedJobs = data?.queues.failed_jobs ?? null;
    const failedTone: MetricTone =
        failedJobs === null
            ? 'outline'
            : failedJobs > 0
              ? 'destructive-soft'
              : 'success';

    return (
        <section
            aria-label={t('system_health.metrics.title')}
            className="space-y-4"
            data-testid="system-health-metrics-panel"
        >
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div className="space-y-0.5">
                    <h2 className="text-base font-semibold text-foreground">
                        {t('system_health.metrics.title')}
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {data
                            ? `${t('system_health.metrics.updated_at')}: ${formatDateTime(data.generated_at)}`
                            : t('system_health.metrics.description')}
                    </p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11 w-full sm:w-auto"
                    disabled={query.isFetching}
                    onClick={() => {
                        void query.refetch();
                    }}
                >
                    {query.isFetching ? (
                        <Loader2 className="size-4 animate-spin" />
                    ) : (
                        <RefreshCw className="size-4" />
                    )}
                    {t('system_health.metrics.refresh')}
                </Button>
            </div>

            {query.isLoading && !data ? (
                <Card className="gap-2 bg-card p-5">
                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        {t('system_health.metrics.loading')}
                    </div>
                </Card>
            ) : query.isError && !data ? (
                <Card className="gap-3 bg-card p-5">
                    <p className="text-sm text-destructive-foreground">
                        {t('system_health.metrics.load_failed')}
                    </p>
                    <div>
                        <Button
                            type="button"
                            variant="secondary"
                            className="min-h-11"
                            onClick={() => {
                                void query.refetch();
                            }}
                        >
                            {t('system_health.metrics.retry')}
                        </Button>
                    </div>
                </Card>
            ) : data ? (
                <>
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <Card
                            className="gap-2 bg-card p-4"
                            data-testid="system-health-metric-card"
                        >
                            <p className="min-h-10 text-sm text-muted-foreground">
                                {t('system_health.metrics.kpi_threads')}
                            </p>
                            <p className="text-2xl font-semibold text-foreground tabular-nums">
                                {int(data.database.threads_running)}
                                <span className="text-muted-foreground">
                                    {' '}
                                    / {int(data.database.threads_connected)}
                                </span>
                            </p>
                            <p className="text-xs text-muted-foreground tabular-nums">
                                {t('system_health.metrics.max_connections')}:{' '}
                                {int(data.database.max_connections)} (
                                {pct(data.database.connection_usage_pct)})
                            </p>
                        </Card>

                        <Card
                            className="gap-2 bg-card p-4"
                            data-testid="system-health-metric-card"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <p className="min-h-10 flex-1 text-sm text-muted-foreground">
                                    {t('system_health.metrics.kpi_buffer_pool')}
                                </p>
                                <Badge
                                    variant={
                                        KPI_TONES[
                                            ratioQualityTone(
                                                data.database
                                                    .buffer_pool_hit_ratio_pct,
                                            )
                                        ]
                                    }
                                    className="shrink-0"
                                >
                                    {t(
                                        KPI_TONE_LABEL_KEYS[
                                            ratioQualityTone(
                                                data.database
                                                    .buffer_pool_hit_ratio_pct,
                                            )
                                        ],
                                    )}
                                </Badge>
                            </div>
                            <p
                                className={`text-2xl font-semibold tabular-nums ${toneTextClass(ratioQualityTone(data.database.buffer_pool_hit_ratio_pct))}`}
                            >
                                {pct(data.database.buffer_pool_hit_ratio_pct)}
                            </p>
                            <Progress
                                value={clampPercent(
                                    data.database.buffer_pool_hit_ratio_pct,
                                )}
                            />
                        </Card>

                        <Card
                            className="gap-2 bg-card p-4"
                            data-testid="system-health-metric-card"
                        >
                            <p className="min-h-10 text-sm text-muted-foreground">
                                {t('system_health.metrics.kpi_pending_jobs')}
                            </p>
                            <p className="text-2xl font-semibold text-foreground tabular-nums">
                                {int(pendingTotal)}
                            </p>
                            <div className="flex items-center gap-2">
                                <Badge variant={KPI_TONES[failedTone]}>
                                    {t('system_health.metrics.failed_jobs')}:{' '}
                                    {int(failedJobs)}
                                </Badge>
                            </div>
                        </Card>

                        <Card
                            className="gap-2 bg-card p-4"
                            data-testid="system-health-metric-card"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <p className="min-h-10 flex-1 text-sm text-muted-foreground">
                                    {t('system_health.metrics.kpi_disk')}
                                </p>
                                <Badge
                                    variant={
                                        KPI_TONES[
                                            usageTone(
                                                data.storage.disk_used_pct,
                                            )
                                        ]
                                    }
                                    className="shrink-0"
                                >
                                    {t(
                                        KPI_TONE_LABEL_KEYS[
                                            usageTone(
                                                data.storage.disk_used_pct,
                                            )
                                        ],
                                    )}
                                </Badge>
                            </div>
                            <p className="text-2xl font-semibold text-foreground tabular-nums">
                                {pct(data.storage.disk_used_pct)}
                            </p>
                            <p className="text-xs text-muted-foreground tabular-nums">
                                {t('system_health.metrics.disk_free')}:{' '}
                                {num(data.storage.disk_free_gb)} GB
                            </p>
                            <Progress
                                value={clampPercent(data.storage.disk_used_pct)}
                            />
                        </Card>
                    </div>

                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="flex flex-row items-center justify-between p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.db_title')}
                                </CardTitle>
                                <Badge variant="outline">
                                    {data.database.driver}
                                </Badge>
                            </CardHeader>
                            <CardContent className="space-y-3 p-0">
                                <dl className="space-y-2">
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.db_size',
                                        )}
                                        value={`${num(data.database.db_size_mb)} MB`}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.row_lock_waits',
                                        )}
                                        value={int(
                                            data.database.row_lock_waits,
                                        )}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.slow_queries',
                                        )}
                                        value={int(data.database.slow_queries)}
                                    />
                                </dl>
                                {data.database.top_tables.length > 0 ? (
                                    <div className="space-y-1.5 pt-2">
                                        <p className="text-xs font-medium text-muted-foreground">
                                            {t(
                                                'system_health.metrics.top_tables',
                                            )}
                                        </p>
                                        <ul className="space-y-1">
                                            {data.database.top_tables.map(
                                                (tbl) => (
                                                    <li
                                                        key={tbl.name}
                                                        className="flex items-baseline justify-between gap-2 text-xs"
                                                    >
                                                        <span className="min-w-0 font-mono break-all text-foreground">
                                                            {tbl.name}
                                                        </span>
                                                        <span className="shrink-0 text-muted-foreground tabular-nums">
                                                            {num(
                                                                tbl.size_mb,
                                                                2,
                                                            )}{' '}
                                                            MB
                                                        </span>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    </div>
                                ) : null}
                            </CardContent>
                        </Card>

                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="flex flex-row items-center justify-between p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.queue_title')}
                                </CardTitle>
                                <Badge variant="outline">
                                    {data.queues.connection}
                                </Badge>
                            </CardHeader>
                            <CardContent className="space-y-2 p-0">
                                <dl className="space-y-2">
                                    {data.queues.queues.map((q) => (
                                        <MetricRow
                                            key={q.name}
                                            label={q.name}
                                            value={int(q.pending)}
                                            mono
                                        />
                                    ))}
                                </dl>
                                <div className="flex items-center justify-between pt-1 text-sm">
                                    <span className="text-muted-foreground">
                                        {t('system_health.metrics.failed_jobs')}
                                    </span>
                                    <Badge variant={KPI_TONES[failedTone]}>
                                        {int(failedJobs)}
                                    </Badge>
                                </div>
                            </CardContent>
                        </Card>

                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="flex flex-row items-center justify-between p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.cache_title')}
                                </CardTitle>
                                <Badge variant="outline">
                                    {data.cache.driver} · {data.cache.backend}
                                </Badge>
                            </CardHeader>
                            <CardContent className="space-y-2 p-0">
                                <dl className="space-y-2">
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.used_memory',
                                        )}
                                        value={
                                            data.cache.used_memory_mb === null
                                                ? '-'
                                                : `${num(data.cache.used_memory_mb)} MB`
                                        }
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.max_memory',
                                        )}
                                        value={
                                            data.cache.maxmemory_mb === null
                                                ? '-'
                                                : `${num(data.cache.maxmemory_mb)} MB`
                                        }
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.evicted_keys',
                                        )}
                                        value={int(data.cache.evicted_keys)}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.hit_rate',
                                        )}
                                        value={pct(data.cache.hit_rate_pct)}
                                    />
                                </dl>
                                {data.cache.used_memory_mb === null ? (
                                    <p className="pt-1 text-xs text-muted-foreground">
                                        {t(
                                            'system_health.metrics.cache_null_hint',
                                        )}
                                    </p>
                                ) : null}
                            </CardContent>
                        </Card>

                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="flex flex-row items-center justify-between p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.php_title')}
                                </CardTitle>
                                <Badge
                                    variant={
                                        data.php.opcache_enabled
                                            ? 'success'
                                            : 'outline'
                                    }
                                >
                                    OPcache
                                </Badge>
                            </CardHeader>
                            <CardContent className="space-y-2 p-0">
                                <dl className="space-y-2">
                                    <MetricRow
                                        label="PHP"
                                        value={`${data.php.version} (${data.php.sapi})`}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.memory_limit',
                                        )}
                                        value={data.php.memory_limit_raw || '-'}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.process_memory',
                                        )}
                                        value={`${num(data.php.current_memory_mb)} MB`}
                                    />
                                </dl>
                            </CardContent>
                        </Card>

                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.storage_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-2 p-0">
                                <dl className="space-y-2">
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.disk_free',
                                        )}
                                        value={`${num(data.storage.disk_free_gb)} GB`}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.disk_total',
                                        )}
                                        value={`${num(data.storage.disk_total_gb)} GB`}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.kpi_disk',
                                        )}
                                        value={pct(data.storage.disk_used_pct)}
                                    />
                                </dl>
                                <Progress
                                    value={clampPercent(
                                        data.storage.disk_used_pct,
                                    )}
                                />
                            </CardContent>
                        </Card>

                        <Card
                            className="gap-3 bg-card p-5"
                            data-testid="system-health-metric-card"
                        >
                            <CardHeader className="flex flex-row items-center justify-between p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.metrics.backup_title')}
                                </CardTitle>
                                <Badge
                                    variant={
                                        data.backups.available
                                            ? 'success'
                                            : 'outline'
                                    }
                                >
                                    {data.backups.available
                                        ? t('system_health.metrics.available')
                                        : t(
                                              'system_health.metrics.unavailable',
                                          )}
                                </Badge>
                            </CardHeader>
                            <CardContent className="space-y-2 p-0">
                                <dl className="space-y-2">
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.backup_count',
                                        )}
                                        value={int(data.backups.count)}
                                    />
                                    <MetricRow
                                        label={t(
                                            'system_health.metrics.backup_age',
                                        )}
                                        value={
                                            data.backups.age_hours === null
                                                ? '-'
                                                : `${num(data.backups.age_hours)} ${t('system_health.metrics.hours')}`
                                        }
                                    />
                                </dl>
                                <p className="pt-1 text-xs text-muted-foreground">
                                    {t('system_health.metrics.backup_latest')}:{' '}
                                    {formatDateTime(data.backups.newest_at)}
                                </p>
                            </CardContent>
                        </Card>
                    </div>
                </>
            ) : null}
        </section>
    );
}

export default SystemHealthMetricsPanel;
