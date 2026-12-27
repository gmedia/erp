import DashboardPageShell from '@/components/common/DashboardPageShell';
import {
    PageBanner,
    type PageBannerTone,
} from '@/components/common/PageBanner';
import GoLiveReadinessCard from '@/components/system-health/GoLiveReadinessCard';
import SystemHealthMetricsPanel from '@/components/system-health/SystemHealthMetricsPanel';
import { useGoLiveReadiness } from '@/components/system-health/useGoLiveReadiness';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    downloadBackupArchive,
    useBackupArchives,
    useRunSystemHealthCheck,
    useSystemHealth,
    useTelemetryStatus,
    type BackupArchive,
    type SystemHealthComponent,
    type SystemHealthData,
    type SystemHealthStatus,
} from '@/hooks/useSystemHealth';
import { BreadcrumbItem } from '@/types';
import { formatFileSize } from '@/utils/format-file-size';
import { formatNumber } from '@/utils/formatters';
import { Download, Loader2, Play } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'System Health',
        titleKey: 'menu.system_health',
        href: '/system-health',
    },
];

const STATUS_TEXT_CLASS: Record<SystemHealthStatus, string> = {
    ok: 'text-success',
    warning: 'text-warning',
    failed: 'text-destructive-foreground',
    crashed: 'text-destructive-foreground',
    skipped: 'text-muted-foreground',
    unknown: 'text-muted-foreground',
};

const OVERALL_TONE: Record<SystemHealthData['overall'], PageBannerTone> = {
    ok: 'success',
    warning: 'warning',
    failed: 'destructive',
    unknown: 'info',
};

function formatDateTime(
    value: string | null | undefined,
    locale: string,
): string {
    if (!value) {
        return '-';
    }
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? '-'
        : date.toLocaleString(locale === 'id' ? 'id-ID' : 'en-US');
}

function backupFilename(archive: BackupArchive): string {
    const date = new Date(archive.created_at);

    if (Number.isNaN(date.getTime())) {
        return 'backup.zip';
    }

    const pad = (value: number) => String(value).padStart(2, '0');

    return (
        [
            'backup',
            date.getFullYear(),
            pad(date.getMonth() + 1),
            pad(date.getDate()),
            `${pad(date.getHours())}-${pad(date.getMinutes())}-${pad(date.getSeconds())}`,
        ].join('-') + '.zip'
    );
}

function formatLocaleDecimal(
    value: number,
    locale: string,
    maximumFractionDigits = 1,
): string {
    return new Intl.NumberFormat(locale === 'id' ? 'id-ID' : 'en-US', {
        maximumFractionDigits,
    }).format(value);
}

function formatSummary(
    component: SystemHealthComponent,
    t: (key: string, params?: Record<string, string>) => string,
    locale: string,
): string | null {
    const { summary, summary_code: summaryCode, name, meta } = component;

    if (summaryCode) {
        return t(summaryCode);
    }

    if (name === 'backup') {
        const ageHours = Number(meta.age_hours);

        if (Number.isFinite(ageHours)) {
            return t('system_health.backup.age', {
                hours: formatLocaleDecimal(ageHours, locale),
            });
        }
    }

    if (!summary) {
        return null;
    }

    if (name === 'redis' && /^\d+(\.\d+)?$/.test(summary)) {
        return `${formatNumber(summary, { maximumFractionDigits: 1 })} MB`;
    }

    const percent = /^(\d+)% memori$/.exec(summary);
    if (percent) {
        return t('system_health.container.memory_summary', {
            percent: formatNumber(percent[1]),
        });
    }

    return summary;
}

function cpuSummary(
    component: SystemHealthComponent,
    t: (key: string, params?: Record<string, string>) => string,
): string | null {
    if (component.name !== 'container_resources') {
        return null;
    }

    const cores = Number(component.meta.cpu_cores);

    if (!Number.isFinite(cores) || cores <= 0) {
        return null;
    }

    const load = Number(component.meta.cpu_load_1m);

    return t('system_health.container.cpu_summary', {
        cores: formatNumber(cores, { maximumFractionDigits: 2 }),
        load: Number.isFinite(load)
            ? formatNumber(load, { maximumFractionDigits: 2 })
            : '-',
    });
}

function StatusLabel({ status }: Readonly<{ status: SystemHealthStatus }>) {
    const { t } = useTranslation();

    return (
        <span className={`text-sm font-medium ${STATUS_TEXT_CLASS[status]}`}>
            {t(`system_health.status.${status}`)}
        </span>
    );
}

function ComponentCard({
    component,
    checkedAt,
}: Readonly<{ component: SystemHealthComponent; checkedAt: string | null }>) {
    const { t, locale } = useTranslation();
    const summary = formatSummary(component, t, locale);
    const cpu = cpuSummary(component, t);
    const title =
        component.name === 'container_resources' && cpu === null
            ? t('system_health.components.container_memory_only')
            : component.label;
    const message = component.message_code
        ? t(component.message_code, component.message_params)
        : component.message;
    const headline = summary ?? t(`system_health.status.${component.status}`);

    return (
        <Card className="gap-3 bg-card p-5" data-testid="system-health-card">
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2 p-0">
                <CardTitle className="text-base font-semibold">
                    {title}
                </CardTitle>
                <StatusLabel status={component.status} />
            </CardHeader>
            <CardContent className="space-y-1 p-0">
                <p className="text-2xl font-semibold tabular-nums">
                    {headline}
                </p>
                {cpu && (
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {cpu}
                    </p>
                )}
                {message && (
                    <p className="text-sm text-muted-foreground">{message}</p>
                )}
                <p className="text-xs text-muted-foreground">
                    {t('system_health.checked_at')}:{' '}
                    {formatDateTime(checkedAt, locale)}
                </p>
            </CardContent>
        </Card>
    );
}

function TelemetryStatusCard() {
    const { t, locale } = useTranslation();
    const telemetry = useTelemetryStatus();
    const status = telemetry.data;
    const enabled = status?.enabled === true;

    return (
        <Card
            className="gap-3 bg-card p-5"
            data-testid="system-health-otel-card"
        >
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2 p-0">
                <CardTitle className="text-base font-semibold">
                    {t('system_health.telemetry.title')}
                </CardTitle>
                {status ? (
                    <Badge variant={enabled ? 'success' : 'neutral'}>
                        {enabled
                            ? t('system_health.telemetry.enabled')
                            : t('system_health.telemetry.disabled')}
                    </Badge>
                ) : (
                    <Badge variant="neutral">
                        {t('system_health.telemetry.loading')}
                    </Badge>
                )}
            </CardHeader>
            <CardContent className="p-0">
                {telemetry.isError ? (
                    <p className="text-sm text-muted-foreground">
                        {t('system_health.telemetry.unavailable')}
                    </p>
                ) : status ? (
                    <dl className="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.service')}
                        </dt>
                        <dd className="font-medium">{status.service_name}</dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.protocol')}
                        </dt>
                        <dd className="tabular-nums">
                            {status.exporter_protocol}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.endpoint')}
                        </dt>
                        <dd className="break-all tabular-nums">
                            {status.endpoint_host ??
                                t('system_health.telemetry.not_configured')}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.max_spans_per_batch')}
                        </dt>
                        <dd className="tabular-nums">
                            {formatNumber(status.max_spans_per_batch)}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.timeouts')}
                        </dt>
                        <dd className="tabular-nums">
                            {t('system_health.telemetry.timeouts_value', {
                                connect: formatLocaleDecimal(
                                    status.connect_timeout_seconds,
                                    locale,
                                    2,
                                ),
                                timeout: formatLocaleDecimal(
                                    status.timeout_seconds,
                                    locale,
                                    2,
                                ),
                            })}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.sample_rate')}
                        </dt>
                        <dd className="tabular-nums">
                            {formatNumber(status.sample_rate, {
                                maximumFractionDigits: 2,
                            })}
                        </dd>
                        <dt className="text-muted-foreground">
                            {t('system_health.telemetry.octane_safe')}
                        </dt>
                        <dd>
                            {status.octane_safe
                                ? t('system_health.telemetry.octane_scoped')
                                : t('system_health.telemetry.no')}
                        </dd>
                        {status.configured_header_names.length > 0 && (
                            <>
                                <dt className="text-muted-foreground">
                                    {t(
                                        'system_health.telemetry.configured_headers',
                                    )}
                                </dt>
                                <dd className="break-all">
                                    {status.configured_header_names.join(', ')}
                                </dd>
                            </>
                        )}
                    </dl>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {t('system_health.telemetry.loading_status')}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

export default function SystemHealthPage() {
    const { t, locale } = useTranslation();
    const query = useSystemHealth();
    const runCheck = useRunSystemHealthCheck();
    const data = query.data;
    const archives = useBackupArchives(query.isSuccess);
    const readiness = useGoLiveReadiness(query.isSuccess);
    const { can } = usePermissions();
    const canDownload = can('system_health.backup_download');
    const [downloadingId, setDownloadingId] = useState<string | null>(null);
    const [downloadError, setDownloadError] = useState(false);

    const handleDownload = async (archive: BackupArchive) => {
        setDownloadingId(archive.id);
        setDownloadError(false);

        try {
            await downloadBackupArchive(archive.id, backupFilename(archive));
        } catch {
            setDownloadError(true);
        } finally {
            setDownloadingId(null);
        }
    };

    const overallTone = data ? OVERALL_TONE[data.overall] : 'info';
    const overallTitle = data
        ? t(`system_health.overall.${data.overall}`)
        : t('system_health.title');
    const isBusy = query.isFetching || runCheck.isPending;

    return (
        <DashboardPageShell
            title={t('system_health.title')}
            heading="System Health"
            headingKey="menu.system_health"
            description="Status komponen sistem, riwayat masalah, dan informasi versi."
            descriptionKey="system_health.description"
            breadcrumbs={breadcrumbs}
            toolbar={
                <Button
                    size="sm"
                    className="w-full gap-2 sm:w-auto"
                    onClick={() => runCheck.mutate()}
                    disabled={isBusy}
                    data-testid="system-health-run-check"
                >
                    {runCheck.isPending ? (
                        <Loader2 className="h-4 w-4 animate-spin" />
                    ) : (
                        <Play className="h-4 w-4" />
                    )}
                    {t('system_health.run_check')}
                </Button>
            }
            isLoading={query.isLoading}
            isError={query.isError}
            error={query.error}
            errorTitle={t('system_health.load_failed')}
            errorMessage={t('system_health.load_failed')}
            refetch={() => query.refetch()}
        >
            {data && (
                <>
                    <div data-testid="system-health-overall">
                        <PageBanner tone={overallTone} title={overallTitle}>
                            {data.checked_at
                                ? `${t('system_health.checked_at')}: ${formatDateTime(data.checked_at, locale)}`
                                : t('system_health.never_checked')}
                        </PageBanner>
                    </div>

                    <GoLiveReadinessCard readiness={readiness} />

                    <section className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {data.components.map((component) => (
                            <ComponentCard
                                key={component.name}
                                component={component}
                                checkedAt={data.checked_at}
                            />
                        ))}
                    </section>

                    <Card
                        className="gap-3 bg-card p-5"
                        data-testid="system-health-backups"
                    >
                        <CardHeader className="p-0">
                            <CardTitle className="text-base font-semibold">
                                {t('system_health.backups.title')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3 p-0">
                            <p className="text-sm text-muted-foreground">
                                {t('system_health.backups.description')}
                            </p>

                            {archives.isLoading ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('system_health.backups.loading')}
                                </p>
                            ) : archives.isError ? (
                                <p className="text-sm text-destructive-foreground">
                                    {t('system_health.backups.load_failed')}
                                </p>
                            ) : archives.data &&
                              archives.data.archives.length > 0 ? (
                                <>
                                    <div className="flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted-foreground">
                                        <span>
                                            {t('system_health.backups.count', {
                                                count: String(
                                                    archives.data.summary.count,
                                                ),
                                            })}
                                        </span>
                                        <span>
                                            {t(
                                                'system_health.backups.total_size',
                                                {
                                                    size: formatFileSize(
                                                        archives.data.summary
                                                            .total_size_bytes,
                                                    ),
                                                },
                                            )}
                                        </span>
                                        {archives.data.summary.newest_at && (
                                            <span>
                                                {t(
                                                    'system_health.backups.newest',
                                                    {
                                                        date: formatDateTime(
                                                            archives.data
                                                                .summary
                                                                .newest_at,
                                                            locale,
                                                        ),
                                                    },
                                                )}
                                            </span>
                                        )}
                                    </div>

                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'system_health.backups.date',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'system_health.backups.size',
                                                    )}
                                                </TableHead>
                                                {canDownload && (
                                                    <TableHead className="text-right">
                                                        {t(
                                                            'system_health.backups.actions',
                                                        )}
                                                    </TableHead>
                                                )}
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {archives.data.archives.map(
                                                (archive) => (
                                                    <TableRow
                                                        key={archive.id}
                                                        data-testid="system-health-backup-row"
                                                    >
                                                        <TableCell className="whitespace-normal tabular-nums">
                                                            {formatDateTime(
                                                                archive.created_at,
                                                                locale,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatFileSize(
                                                                archive.size_bytes,
                                                            )}
                                                        </TableCell>
                                                        {canDownload && (
                                                            <TableCell className="text-right">
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="gap-1"
                                                                    onClick={() =>
                                                                        void handleDownload(
                                                                            archive,
                                                                        )
                                                                    }
                                                                    disabled={
                                                                        downloadingId ===
                                                                        archive.id
                                                                    }
                                                                    data-testid="system-health-backup-download"
                                                                >
                                                                    {downloadingId ===
                                                                    archive.id ? (
                                                                        <Loader2 className="h-4 w-4 animate-spin" />
                                                                    ) : (
                                                                        <Download className="h-4 w-4" />
                                                                    )}
                                                                    {t(
                                                                        'system_health.backups.download',
                                                                    )}
                                                                </Button>
                                                            </TableCell>
                                                        )}
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>

                                    {!canDownload && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'system_health.backups.permission_hint',
                                            )}
                                        </p>
                                    )}
                                </>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    {t('system_health.backups.empty')}
                                </p>
                            )}

                            {downloadError && (
                                <p className="text-sm text-destructive-foreground">
                                    {t('system_health.backups.download_failed')}
                                </p>
                            )}

                            <p className="text-xs text-muted-foreground">
                                {t('system_health.backups.sensitive_warning')}
                            </p>
                        </CardContent>
                    </Card>

                    <SystemHealthMetricsPanel />

                    <TelemetryStatusCard />

                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card className="gap-3 bg-card p-5">
                            <CardHeader className="p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.history_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                {data.history.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('system_health.history_empty')}
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-border">
                                        {data.history.map((item, index) => (
                                            <li
                                                key={`${item.check}-${item.checked_at}-${index}`}
                                                className="flex flex-col gap-0.5 py-2"
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-medium">
                                                        {item.check}
                                                    </span>
                                                    <StatusLabel
                                                        status={item.status}
                                                    />
                                                </div>
                                                {(item.message_code ||
                                                    item.message) && (
                                                    <span className="text-sm text-muted-foreground">
                                                        {item.message_code
                                                            ? t(
                                                                  item.message_code,
                                                                  item.message_params,
                                                              )
                                                            : item.message}
                                                    </span>
                                                )}
                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                    {formatDateTime(
                                                        item.checked_at,
                                                        locale,
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </CardContent>
                        </Card>

                        <Card className="gap-3 bg-card p-5">
                            <CardHeader className="p-0">
                                <CardTitle className="text-base font-semibold">
                                    {t('system_health.version_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                <dl className="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
                                    <dt className="text-muted-foreground">
                                        {t('system_health.version.app')}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {data.version.app}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        {t('system_health.version.php')}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {data.version.php}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        {t('system_health.version.laravel')}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {data.version.laravel}
                                    </dd>
                                </dl>
                            </CardContent>
                        </Card>
                    </div>
                </>
            )}
        </DashboardPageShell>
    );
}
