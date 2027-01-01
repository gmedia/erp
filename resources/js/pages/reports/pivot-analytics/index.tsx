import { PivotChart } from '@/components/analytics/PivotChart';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { DashboardLayoutDialog } from '@/components/dashboard/DashboardLayoutDialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    PivotAxisEntry,
    PivotChartType,
    PivotDatasetKey,
    PivotDimensionKey,
    PivotMetricKey,
    PivotResult,
} from '@/types/pivot-analytics';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError, parseApiError } from '@/utils/errorHandling';
import { formatCurrency, formatNumber } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import { ChartColumn, Download, Layers, Settings2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const DATASETS: readonly PivotDatasetKey[] = [
    'sales_invoices',
    'purchase_bills',
    'journal_lines',
];

const METRICS: readonly PivotMetricKey[] = ['sum', 'count'];

const CHART_TYPES: readonly PivotChartType[] = ['bar', 'stacked_bar', 'line'];

const DATASET_DIMENSIONS: Record<PivotDatasetKey, PivotDimensionKey[]> = {
    sales_invoices: ['month', 'branch', 'status', 'customer'],
    purchase_bills: ['month', 'branch', 'status', 'supplier'],
    journal_lines: ['month', 'branch', 'status', 'account_type'],
};

function defaultRange(): { dateFrom: string; dateTo: string } {
    const now = new Date();
    const first = new Date(now.getFullYear(), now.getMonth(), 1);

    return {
        dateFrom: toDateInputValue(first),
        dateTo: toDateInputValue(now),
    };
}

export default function PivotAnalyticsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canView = can('financial_dashboard');

    const range = useMemo(() => defaultRange(), []);

    const [dataset, setDataset] = useState<PivotDatasetKey>('sales_invoices');
    const [rowDim, setRowDim] = useState<PivotDimensionKey>('month');
    const [colDim, setColDim] = useState<PivotDimensionKey>('status');
    const [metric, setMetric] = useState<PivotMetricKey>('sum');
    const [dateFrom, setDateFrom] = useState(range.dateFrom);
    const [dateTo, setDateTo] = useState(range.dateTo);
    const [view, setView] = useState<'table' | 'chart'>('table');
    const [chartType, setChartType] = useState<PivotChartType>('bar');
    const [widgetDialogOpen, setWidgetDialogOpen] = useState(false);
    const [exporting, setExporting] = useState(false);

    const availableDimensions = DATASET_DIMENSIONS[dataset];

    const params = useMemo(
        () => ({
            dataset,
            row_dim: rowDim,
            col_dim: colDim,
            metric,
            date_from: dateFrom,
            date_to: dateTo,
        }),
        [dataset, rowDim, colDim, metric, dateFrom, dateTo],
    );

    const dateReady =
        /^\d{4}-\d{2}-\d{2}$/.test(dateFrom) &&
        /^\d{4}-\d{2}-\d{2}$/.test(dateTo);

    const pivotQuery = useQuery<PivotResult>({
        queryKey: ['pivot-analytics', params],
        queryFn: async () => {
            const response = await axios.get<{ data: PivotResult }>(
                '/api/analytics/pivot',
                { params },
            );

            return response.data.data;
        },
        enabled: canView && dateReady,
        retry: false,
        staleTime: 30_000,
    });

    const handleDatasetChange = (value: string) => {
        const next = value as PivotDatasetKey;
        const dimensions = DATASET_DIMENSIONS[next];

        setDataset(next);
        setRowDim(
            dimensions.includes(rowDim) ? rowDim : (dimensions[0] ?? 'month'),
        );
        setColDim(
            dimensions.includes(colDim)
                ? colDim
                : (dimensions[2] ?? dimensions[1] ?? 'status'),
        );
    };

    const handleExport = async () => {
        if (!dateReady || exporting) {
            return;
        }

        setExporting(true);

        try {
            const response = await axios.get<Blob>(
                '/api/analytics/pivot/export',
                { params, responseType: 'blob' },
            );
            const blob =
                response.data instanceof Blob
                    ? response.data
                    : new Blob([String(response.data)], { type: 'text/csv' });
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `pivot_analytics_${dataset}_${dateFrom}_${dateTo}.csv`;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            URL.revokeObjectURL(url);
        } catch (error) {
            handleApiError(error, t('pivot_analytics.export_failed'));
        } finally {
            setExporting(false);
        }
    };

    const dimLabel = (key: string): string => {
        const translationKey = `pivot_analytics.dim.${key}`;
        const translated = t(translationKey);

        return translated === translationKey ? key : translated;
    };

    const axisLabel = (entry: PivotAxisEntry): string =>
        entry.key === 'other' ? t('pivot_analytics.dim.other') : entry.label;

    const formatMetricValue = (value: string): string =>
        metric === 'sum' ? formatCurrency(value) : formatNumber(value);

    const result = pivotQuery.data;
    const hasData =
        result !== undefined &&
        result.rows.length > 0 &&
        result.columns.length > 0;

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('menu.dashboard'), href: '/dashboard' },
                {
                    title: t('pivot_analytics.title'),
                    href: '/reports/pivot-analytics',
                },
            ]}
        >
            <Helmet>
                <title>{t('pivot_analytics.title')}</title>
            </Helmet>
            <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                <PageHeader
                    title={t('pivot_analytics.title')}
                    description={t('pivot_analytics.description')}
                    actions={
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setWidgetDialogOpen(true)}
                            >
                                <Settings2 className="h-4 w-4" />
                                {t('pivot_analytics.manage_widgets')}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => void handleExport()}
                                disabled={!canView || !dateReady || exporting}
                            >
                                <Download className="h-4 w-4" />
                                {t('pivot_analytics.export_csv')}
                            </Button>
                        </>
                    }
                />

                {!canView ? (
                    <PageBanner
                        tone="destructive"
                        title={t('pivot_analytics.no_permission')}
                    />
                ) : (
                    <>
                        <Card>
                            <CardHeader className="pb-2">
                                <CardTitle className="text-base">
                                    {t('pivot_analytics.config_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    <div className="space-y-2">
                                        <label
                                            htmlFor="pivot-dataset"
                                            className="text-sm font-medium"
                                        >
                                            {t('pivot_analytics.dataset')}
                                        </label>
                                        <Select
                                            value={dataset}
                                            onValueChange={handleDatasetChange}
                                        >
                                            <SelectTrigger
                                                id="pivot-dataset"
                                                aria-label={t(
                                                    'pivot_analytics.dataset',
                                                )}
                                            >
                                                <SelectValue
                                                    placeholder={t(
                                                        'pivot_analytics.dataset_placeholder',
                                                    )}
                                                />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {DATASETS.map((item) => (
                                                    <SelectItem
                                                        key={item}
                                                        value={item}
                                                    >
                                                        {t(
                                                            `pivot_analytics.dataset.${item}`,
                                                        )}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-2">
                                        <label
                                            htmlFor="pivot-row-dim"
                                            className="text-sm font-medium"
                                        >
                                            {t('pivot_analytics.row_dim')}
                                        </label>
                                        <Select
                                            value={rowDim}
                                            onValueChange={(value) =>
                                                setRowDim(
                                                    value as PivotDimensionKey,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                id="pivot-row-dim"
                                                aria-label={t(
                                                    'pivot_analytics.row_dim',
                                                )}
                                            >
                                                <SelectValue
                                                    placeholder={t(
                                                        'pivot_analytics.dim_placeholder',
                                                    )}
                                                />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {availableDimensions.map(
                                                    (dimension) => (
                                                        <SelectItem
                                                            key={dimension}
                                                            value={dimension}
                                                        >
                                                            {dimLabel(
                                                                dimension,
                                                            )}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-2">
                                        <label
                                            htmlFor="pivot-col-dim"
                                            className="text-sm font-medium"
                                        >
                                            {t('pivot_analytics.col_dim')}
                                        </label>
                                        <Select
                                            value={colDim}
                                            onValueChange={(value) =>
                                                setColDim(
                                                    value as PivotDimensionKey,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                id="pivot-col-dim"
                                                aria-label={t(
                                                    'pivot_analytics.col_dim',
                                                )}
                                            >
                                                <SelectValue
                                                    placeholder={t(
                                                        'pivot_analytics.dim_placeholder',
                                                    )}
                                                />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {availableDimensions.map(
                                                    (dimension) => (
                                                        <SelectItem
                                                            key={dimension}
                                                            value={dimension}
                                                        >
                                                            {dimLabel(
                                                                dimension,
                                                            )}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-2">
                                        <label
                                            htmlFor="pivot-metric"
                                            className="text-sm font-medium"
                                        >
                                            {t('pivot_analytics.metric')}
                                        </label>
                                        <Select
                                            value={metric}
                                            onValueChange={(value) =>
                                                setMetric(
                                                    value as PivotMetricKey,
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                id="pivot-metric"
                                                aria-label={t(
                                                    'pivot_analytics.metric',
                                                )}
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {METRICS.map((item) => (
                                                    <SelectItem
                                                        key={item}
                                                        value={item}
                                                    >
                                                        {t(
                                                            `pivot_analytics.metric.${item}`,
                                                        )}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <FilterDatePicker
                                        id="pivot-date-from"
                                        label={{
                                            key: 'pivot_analytics.date_from',
                                            fallback: 'Date from',
                                        }}
                                        value={dateFrom}
                                        onChange={(event) =>
                                            setDateFrom(event.target.value)
                                        }
                                        align="start"
                                    />

                                    <FilterDatePicker
                                        id="pivot-date-to"
                                        label={{
                                            key: 'pivot_analytics.date_to',
                                            fallback: 'Date to',
                                        }}
                                        value={dateTo}
                                        onChange={(event) =>
                                            setDateTo(event.target.value)
                                        }
                                        align="start"
                                    />
                                </div>
                            </CardContent>
                        </Card>

                        {pivotQuery.isError ? (
                            <PageBanner
                                tone="destructive"
                                title={t('pivot_analytics.load_failed')}
                            >
                                {parseApiError(pivotQuery.error).message}
                            </PageBanner>
                        ) : null}

                        {result?.truncated ? (
                            <PageBanner
                                tone="warning"
                                title={t('pivot_analytics.truncated_notice')}
                            />
                        ) : null}

                        {pivotQuery.isLoading ? (
                            <Card>
                                <CardContent className="space-y-3 py-6">
                                    <Skeleton className="h-6 w-48" />
                                    <Skeleton className="h-40 w-full" />
                                </CardContent>
                            </Card>
                        ) : result ? (
                            <Tabs
                                value={view}
                                onValueChange={(value) =>
                                    setView(value as 'table' | 'chart')
                                }
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <TabsList>
                                        <TabsTrigger value="table">
                                            <Layers className="h-4 w-4" />
                                            {t('pivot_analytics.table_view')}
                                        </TabsTrigger>
                                        <TabsTrigger value="chart">
                                            <ChartColumn className="h-4 w-4" />
                                            {t('pivot_analytics.chart_view')}
                                        </TabsTrigger>
                                    </TabsList>
                                    {view === 'chart' ? (
                                        <div className="flex flex-wrap gap-1">
                                            {CHART_TYPES.map((type) => (
                                                <Button
                                                    key={type}
                                                    type="button"
                                                    size="sm"
                                                    variant={
                                                        chartType === type
                                                            ? 'default'
                                                            : 'outline'
                                                    }
                                                    onClick={() =>
                                                        setChartType(type)
                                                    }
                                                >
                                                    {t(
                                                        `pivot_analytics.chart_${type}`,
                                                    )}
                                                </Button>
                                            ))}
                                        </div>
                                    ) : null}
                                </div>

                                <TabsContent value="table">
                                    <Card>
                                        <CardHeader className="pb-2">
                                            <CardTitle className="text-base">
                                                {`${dimLabel(
                                                    result.row_dim,
                                                )} × ${dimLabel(
                                                    result.col_dim,
                                                )}`}
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent>
                                            {!hasData ? (
                                                <p className="py-8 text-center text-sm text-muted-foreground">
                                                    {t(
                                                        'pivot_analytics.no_data',
                                                    )}
                                                </p>
                                            ) : (
                                                <Table>
                                                    <TableHeader>
                                                        <TableRow>
                                                            <TableHead className="sticky left-0 bg-background">
                                                                {dimLabel(
                                                                    result.row_dim,
                                                                )}
                                                            </TableHead>
                                                            {result.columns.map(
                                                                (column) => (
                                                                    <TableHead
                                                                        key={
                                                                            column.key
                                                                        }
                                                                        className="text-right whitespace-nowrap"
                                                                    >
                                                                        {axisLabel(
                                                                            column,
                                                                        )}
                                                                    </TableHead>
                                                                ),
                                                            )}
                                                            <TableHead className="text-right font-semibold whitespace-nowrap">
                                                                {t(
                                                                    'pivot_analytics.total',
                                                                )}
                                                            </TableHead>
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {result.rows.map(
                                                            (row) => (
                                                                <TableRow
                                                                    key={
                                                                        row.key
                                                                    }
                                                                >
                                                                    <TableCell className="sticky left-0 bg-background font-medium whitespace-nowrap">
                                                                        {axisLabel(
                                                                            row,
                                                                        )}
                                                                    </TableCell>
                                                                    {result.columns.map(
                                                                        (
                                                                            column,
                                                                        ) => (
                                                                            <TableCell
                                                                                key={
                                                                                    column.key
                                                                                }
                                                                                className="text-right whitespace-nowrap tabular-nums"
                                                                            >
                                                                                {formatMetricValue(
                                                                                    result
                                                                                        .matrix[
                                                                                        row
                                                                                            .key
                                                                                    ]?.[
                                                                                        column
                                                                                            .key
                                                                                    ] ??
                                                                                        '0',
                                                                                )}
                                                                            </TableCell>
                                                                        ),
                                                                    )}
                                                                    <TableCell className="text-right font-semibold whitespace-nowrap tabular-nums">
                                                                        {formatMetricValue(
                                                                            result
                                                                                .row_totals[
                                                                                row
                                                                                    .key
                                                                            ] ??
                                                                                result.grand_total,
                                                                        )}
                                                                    </TableCell>
                                                                </TableRow>
                                                            ),
                                                        )}
                                                    </TableBody>
                                                    <TableFooter>
                                                        <TableRow>
                                                            <TableCell className="sticky left-0 bg-background font-semibold">
                                                                {t(
                                                                    'pivot_analytics.grand_total',
                                                                )}
                                                            </TableCell>
                                                            {result.columns.map(
                                                                (column) => (
                                                                    <TableCell
                                                                        key={
                                                                            column.key
                                                                        }
                                                                        className="text-right font-semibold whitespace-nowrap tabular-nums"
                                                                    >
                                                                        {formatMetricValue(
                                                                            result
                                                                                .col_totals[
                                                                                column
                                                                                    .key
                                                                            ] ??
                                                                                result.grand_total,
                                                                        )}
                                                                    </TableCell>
                                                                ),
                                                            )}
                                                            <TableCell className="text-right font-semibold whitespace-nowrap tabular-nums">
                                                                {formatMetricValue(
                                                                    result.grand_total,
                                                                )}
                                                            </TableCell>
                                                        </TableRow>
                                                    </TableFooter>
                                                </Table>
                                            )}
                                        </CardContent>
                                    </Card>
                                </TabsContent>

                                <TabsContent value="chart">
                                    {!hasData ? (
                                        <Card>
                                            <CardContent className="py-8 text-center text-sm text-muted-foreground">
                                                {t('pivot_analytics.no_data')}
                                            </CardContent>
                                        </Card>
                                    ) : (
                                        <PivotChart
                                            title={t(
                                                'pivot_analytics.chart_title',
                                            )}
                                            chartType={chartType}
                                            rows={result.rows}
                                            columns={result.columns}
                                            matrix={result.matrix}
                                        />
                                    )}
                                </TabsContent>
                            </Tabs>
                        ) : null}
                    </>
                )}
            </div>

            <DashboardLayoutDialog
                open={widgetDialogOpen}
                onOpenChange={setWidgetDialogOpen}
            />
        </AppLayout>
    );
}
