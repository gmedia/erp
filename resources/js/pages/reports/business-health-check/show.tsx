import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useCanonicalUlidRedirect } from '@/hooks/useCanonicalUlidRedirect';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { useQuery } from '@tanstack/react-query';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    Download,
    HeartPulse,
    Loader2,
    Minus,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useParams } from 'react-router-dom';
import { toast } from 'sonner';

import {
    formatPercent,
    formatScore,
    GradeBadge,
    gradeLabel,
    narrativeSourceLabel,
    PriorityBadge,
    profileLabel,
    scopeLabel,
    scoreDelta,
    StatusBadge,
    type BhcDetail,
    type BhcDimension,
} from './shared';

function DeltaIndicator({ item }: Readonly<{ item: BhcDetail }>) {
    const { t } = useTranslation();
    const delta = scoreDelta(item);

    if (delta === null) {
        return (
            <span className="text-sm text-muted-foreground">
                {t('business_health_check.detail.no_previous')}
            </span>
        );
    }

    if (delta === 0) {
        return (
            <span className="inline-flex items-center gap-1 text-sm text-muted-foreground">
                <Minus className="h-4 w-4" />
                {t('business_health_check.detail.delta_stable')}
            </span>
        );
    }

    const positive = delta > 0;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 text-sm font-medium tabular-nums',
                positive ? 'text-success' : 'text-destructive-foreground',
            )}
        >
            {positive ? (
                <TrendingUp className="h-4 w-4" />
            ) : (
                <TrendingDown className="h-4 w-4" />
            )}
            {t(
                positive
                    ? 'business_health_check.detail.delta_up'
                    : 'business_health_check.detail.delta_down',
                { delta: Math.abs(delta).toFixed(1) },
            )}
        </span>
    );
}

function DimensionCard({
    dimension,
    index,
}: Readonly<{ dimension: BhcDimension; index: number }>) {
    const { t } = useTranslation();
    const score = formatScore(dimension.score);

    return (
        <Card
            className="gap-3"
            data-testid="bhc-dimension-card"
            data-dimension-key={dimension.key}
        >
            <CardHeader className="gap-1">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0 space-y-1">
                        <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                            <Badge variant="outline">D{index + 1}</Badge>
                            <span>{dimension.label}</span>
                        </CardTitle>
                        <CardDescription>{dimension.summary}</CardDescription>
                    </div>
                    <div className="flex items-center gap-2">
                        <span
                            className="text-2xl font-bold tabular-nums"
                            data-testid="bhc-dimension-score"
                        >
                            {score}
                        </span>
                        <GradeBadge
                            grade={dimension.grade}
                            label={
                                dimension.grade === null
                                    ? t(
                                          'business_health_check.detail.not_scored',
                                      )
                                    : gradeLabel(t, dimension.grade)
                            }
                        />
                    </div>
                </div>
                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground tabular-nums">
                    <span>
                        {t('business_health_check.detail.base_weight')}:{' '}
                        {formatPercent(dimension.base_weight)}
                    </span>
                    <span>
                        {t('business_health_check.detail.effective_weight')}:{' '}
                        {formatPercent(dimension.effective_weight)}
                    </span>
                    <span>
                        {t('business_health_check.detail.measurable', {
                            measurable: String(dimension.measurable_indicators),
                            total: String(dimension.total_indicators),
                        })}
                    </span>
                </div>
            </CardHeader>
            <CardContent className="space-y-3">
                <p className="text-sm text-muted-foreground">
                    {dimension.narrative}
                </p>
                {dimension.profile_note && (
                    <p className="text-xs text-muted-foreground italic">
                        {dimension.profile_note}
                    </p>
                )}
                <div className="overflow-x-auto rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('business_health_check.indicators.code')}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'business_health_check.indicators.label',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'business_health_check.indicators.value',
                                    )}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'business_health_check.indicators.status',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'business_health_check.indicators.score',
                                    )}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'business_health_check.indicators.target',
                                    )}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {dimension.indicators.map((indicator) => (
                                <TableRow
                                    key={indicator.code}
                                    data-testid="bhc-indicator-row"
                                >
                                    <TableCell className="font-mono text-xs whitespace-nowrap">
                                        {indicator.code}
                                    </TableCell>
                                    <TableCell className="min-w-[160px]">
                                        {indicator.label}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
                                        {indicator.value_label}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            status={indicator.status}
                                            label={
                                                indicator.status_label ||
                                                indicator.status
                                            }
                                        />
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatScore(indicator.score)}
                                    </TableCell>
                                    <TableCell className="min-w-[180px] text-xs text-muted-foreground">
                                        {indicator.target_benchmark}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </CardContent>
        </Card>
    );
}

export default function BusinessHealthCheckShowPage() {
    const { t, locale } = useTranslation();
    const { ulid } = useParams<{ ulid: string }>();
    const [downloading, setDownloading] = useState(false);
    const { can } = usePermissions();
    const canExport = can('business_health_check.export');

    const detailQuery = useQuery({
        queryKey: ['business-health-check', ulid],
        queryFn: async () => {
            const response = await axios.get(
                `/api/business-health-checks/${ulid}`,
            );

            return response.data.data as BhcDetail;
        },
        enabled: Boolean(ulid),
    });

    const detail = detailQuery.data;

    useCanonicalUlidRedirect(
        ulid,
        detail?.ulid,
        (canonicalUlid) => `/reports/business-health-check/${canonicalUlid}`,
    );

    const downloadPdf = async () => {
        if (!detail) return;

        setDownloading(true);
        try {
            const response = await axios.get(
                `/api/business-health-checks/${detail.ulid}/pdf`,
                { responseType: 'blob', params: { locale } },
            );
            const url = URL.createObjectURL(
                new Blob([response.data], { type: 'application/pdf' }),
            );
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `business-health-check-${detail.ulid}.pdf`;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            URL.revokeObjectURL(url);
        } catch {
            toast.error(t('business_health_check.pdf.download_failed'));
        } finally {
            setDownloading(false);
        }
    };

    const title = detail?.title ?? t('menu.business_health_check');
    const breadcrumbs = [
        { title: t('reports.breadcrumbGroup'), href: '#' },
        {
            title: t('menu.business_health_check'),
            href: '/reports/business-health-check',
        },
        { title, href: `/reports/business-health-check/${ulid ?? ''}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <div className="flex w-full min-w-0 flex-col gap-4 p-4">
                <PageHeader
                    title={title}
                    description={
                        detail
                            ? `${detail.period_start} – ${detail.period_end} · ${scopeLabel(t, detail.branch)}`
                            : t(
                                  'business_health_check.detail.loading_description',
                              )
                    }
                    actions={
                        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                            <Button variant="outline" size="sm" asChild>
                                <Link to="/reports/business-health-check">
                                    <ArrowLeft className="mr-2 h-4 w-4" />
                                    {t('business_health_check.detail.back')}
                                </Link>
                            </Button>
                            {detail && canExport && (
                                <Button
                                    size="sm"
                                    onClick={downloadPdf}
                                    disabled={downloading}
                                    data-testid="bhc-download-pdf"
                                >
                                    {downloading ? (
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                    ) : (
                                        <Download className="mr-2 h-4 w-4" />
                                    )}
                                    {downloading
                                        ? t(
                                              'business_health_check.pdf.downloading',
                                          )
                                        : t(
                                              'business_health_check.pdf.download',
                                          )}
                                </Button>
                            )}
                        </div>
                    }
                />

                {detailQuery.isError && (
                    <PageBanner
                        tone="destructive"
                        title={t('business_health_check.detail.load_error')}
                        action={
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                className="h-auto p-0 text-current"
                                onClick={() => void detailQuery.refetch()}
                            >
                                {t('business_health_check.detail.retry')}
                            </Button>
                        }
                    >
                        {t(
                            'business_health_check.detail.load_error_description',
                        )}
                    </PageBanner>
                )}

                {detailQuery.isLoading && (
                    <div className="flex items-center justify-center py-16">
                        <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
                    </div>
                )}

                {detail && (
                    <>
                        <div className="grid gap-4 lg:grid-cols-3">
                            <Card
                                className="gap-3 lg:col-span-2"
                                data-testid="bhc-score-card"
                            >
                                <CardHeader className="gap-1">
                                    <CardDescription>
                                        {t(
                                            'business_health_check.detail.overall_score',
                                        )}
                                    </CardDescription>
                                    <div className="flex flex-wrap items-end gap-3">
                                        <span
                                            className="text-5xl leading-none font-bold tabular-nums"
                                            data-testid="bhc-score-value"
                                        >
                                            {formatScore(detail.overall_score)}
                                        </span>
                                        <span className="pb-1 text-sm text-muted-foreground">
                                            / 100
                                        </span>
                                        <GradeBadge
                                            grade={detail.health_grade}
                                            label={gradeLabel(
                                                t,
                                                detail.health_grade,
                                            )}
                                            testId="bhc-grade-badge"
                                        />
                                    </div>
                                </CardHeader>
                                <CardContent className="space-y-3">
                                    <Progress
                                        value={Number(detail.overall_score)}
                                        aria-label={t(
                                            'business_health_check.detail.overall_score',
                                        )}
                                    />
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <DeltaIndicator item={detail} />
                                        <span
                                            className="text-sm text-muted-foreground tabular-nums"
                                            data-testid="bhc-completeness"
                                        >
                                            {t(
                                                'business_health_check.detail.completeness',
                                            )}
                                            :{' '}
                                            {formatPercent(
                                                detail.data_completeness_pct,
                                            )}
                                        </span>
                                    </div>
                                    <p className="text-sm text-muted-foreground">
                                        {detail.executive_summary.narrative}
                                    </p>
                                </CardContent>
                            </Card>

                            <Card className="gap-2">
                                <CardHeader className="gap-1">
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <HeartPulse className="h-4 w-4 text-primary" />
                                        {t(
                                            'business_health_check.detail.summary_meta',
                                        )}
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <dl className="space-y-2 text-sm">
                                        <div className="flex items-start justify-between gap-3">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    'business_health_check.detail.profile',
                                                )}
                                            </dt>
                                            <dd className="text-right font-medium">
                                                {profileLabel(
                                                    t,
                                                    detail.industry_benchmark_profile,
                                                )}
                                            </dd>
                                        </div>
                                        <div className="flex items-start justify-between gap-3">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    'business_health_check.detail.narrative_source',
                                                )}
                                            </dt>
                                            <dd
                                                className="text-right font-medium"
                                                data-testid="bhc-narrative-source"
                                            >
                                                {narrativeSourceLabel(
                                                    t,
                                                    detail.narrative_source,
                                                )}
                                            </dd>
                                        </div>
                                        <div className="flex items-start justify-between gap-3">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    'business_health_check.detail.comparison_period',
                                                )}
                                            </dt>
                                            <dd className="text-right font-medium tabular-nums">
                                                {detail.comparison_start &&
                                                detail.comparison_end
                                                    ? `${detail.comparison_start} – ${detail.comparison_end}`
                                                    : '—'}
                                            </dd>
                                        </div>
                                        <div className="flex items-start justify-between gap-3">
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    'business_health_check.detail.generated_at',
                                                )}
                                            </dt>
                                            <dd className="text-right font-medium tabular-nums">
                                                {new Date(
                                                    detail.generated_at,
                                                ).toLocaleString(locale)}
                                            </dd>
                                        </div>
                                    </dl>
                                </CardContent>
                            </Card>
                        </div>

                        <Card
                            className="gap-2"
                            data-testid="bhc-executive-summary"
                        >
                            <CardHeader className="gap-1">
                                <CardTitle className="text-base">
                                    {t(
                                        'business_health_check.detail.executive_summary',
                                    )}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 md:grid-cols-2">
                                <div className="space-y-2">
                                    <h3 className="flex items-center gap-2 text-sm font-semibold text-success">
                                        <CheckCircle2 className="h-4 w-4" />
                                        {t(
                                            'business_health_check.detail.positive_highlights',
                                        )}
                                    </h3>
                                    {detail.executive_summary
                                        .positive_highlights.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'business_health_check.detail.none',
                                            )}
                                        </p>
                                    ) : (
                                        <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                                            {detail.executive_summary.positive_highlights.map(
                                                (highlight, index) => (
                                                    <li
                                                        key={`${highlight}-${index}`}
                                                    >
                                                        {highlight}
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </div>
                                <div className="space-y-2">
                                    <h3 className="flex items-center gap-2 text-sm font-semibold text-warning">
                                        <AlertTriangle className="h-4 w-4" />
                                        {t(
                                            'business_health_check.detail.warning_highlights',
                                        )}
                                    </h3>
                                    {detail.executive_summary.warning_highlights
                                        .length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'business_health_check.detail.none',
                                            )}
                                        </p>
                                    ) : (
                                        <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                                            {detail.executive_summary.warning_highlights.map(
                                                (highlight, index) => (
                                                    <li
                                                        key={`${highlight}-${index}`}
                                                    >
                                                        {highlight}
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </div>
                            </CardContent>
                        </Card>

                        <div className="space-y-3">
                            <div className="flex flex-wrap items-baseline justify-between gap-2">
                                <h2 className="text-lg font-semibold">
                                    {t(
                                        'business_health_check.detail.dimensions_title',
                                    )}
                                </h2>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'business_health_check.detail.dimensions_description',
                                    )}
                                </p>
                            </div>
                            <div className="grid gap-4 xl:grid-cols-2">
                                {detail.dimensions_payload.map(
                                    (dimension, index) => (
                                        <DimensionCard
                                            key={dimension.key}
                                            dimension={dimension}
                                            index={index}
                                        />
                                    ),
                                )}
                            </div>
                        </div>

                        <Card
                            className="gap-2"
                            data-testid="bhc-recommendations"
                        >
                            <CardHeader className="gap-1">
                                <CardTitle className="text-base">
                                    {t(
                                        'business_health_check.detail.recommendations_title',
                                    )}
                                </CardTitle>
                                <CardDescription>
                                    {t(
                                        'business_health_check.detail.recommendations_description',
                                    )}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                {detail.priority_recommendations.length ===
                                0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'business_health_check.detail.no_recommendations',
                                        )}
                                    </p>
                                ) : (
                                    <ul className="space-y-3">
                                        {detail.priority_recommendations.map(
                                            (recommendation, index) => (
                                                <li
                                                    key={`${recommendation.indicator_code}-${recommendation.priority_level}-${index}`}
                                                    className="rounded-md border p-3"
                                                    data-testid="bhc-recommendation"
                                                >
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <PriorityBadge
                                                            priority={
                                                                recommendation.priority_level
                                                            }
                                                            label={t(
                                                                `business_health_check.priorities.${recommendation.priority_level}`,
                                                            )}
                                                        />
                                                        <span className="font-medium">
                                                            {
                                                                recommendation.title
                                                            }
                                                        </span>
                                                        <span className="font-mono text-xs text-muted-foreground">
                                                            {
                                                                recommendation.indicator_code
                                                            }
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 text-sm text-muted-foreground">
                                                        {t(
                                                            'business_health_check.detail.current_value',
                                                        )}
                                                        :{' '}
                                                        {
                                                            recommendation.current_value
                                                        }{' '}
                                                        ·{' '}
                                                        {t(
                                                            'business_health_check.detail.target_benchmark',
                                                        )}
                                                        :{' '}
                                                        {
                                                            recommendation.target_benchmark
                                                        }
                                                    </p>
                                                    <p className="mt-1 text-sm">
                                                        {
                                                            recommendation.action_detail
                                                        }
                                                    </p>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                )}
                            </CardContent>
                        </Card>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
