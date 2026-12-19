import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { PivotSchedulesPanel } from '@/components/pivot-bi/PivotSchedulesPanel';
import { apiErrorMessage } from '@/components/pivot-bi/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { formatNumber } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import {
    ArrowDown,
    ArrowUp,
    Download,
    Play,
    Plus,
    Save,
    Trash2,
    X,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

/** Batas sama dengan PivotDatasetRegistry di backend (T6A-PR8). */
const MAX_ROW_DIMENSIONS = 3;
const MAX_COLUMN_DIMENSIONS = 2;
const MAX_METRICS = 5;
const MAX_FILTERS = 5;

type CatalogEntry = { key: string; label: string; type?: string };
type PivotDataset = {
    key: string;
    label: string;
    dimensions: CatalogEntry[];
    metrics: CatalogEntry[];
};

type PivotFilter = { dimension: string; value: string };

type PivotConfig = {
    dataset: string;
    rows: string[];
    columns: string[];
    metrics: string[];
    filters: PivotFilter[];
    date_from: string;
    date_to: string;
};

type PivotResult = {
    dataset: string;
    rows: { key: string; label: string }[];
    columns: { key: string; label: string }[];
    cells: {
        row_key: string;
        col_key: string;
        metrics: Record<string, string>;
    }[];
    totals: Record<string, string>;
};

type SavedDefinition = {
    id: number;
    ulid: string;
    name: string;
    dataset: string;
    config: Omit<PivotConfig, 'dataset' | 'date_from' | 'date_to'> & {
        date_from?: string;
        date_to?: string;
    };
    is_shared: boolean;
};

type DefinitionsResponse = { data: SavedDefinition[] };

function defaultRange(): { date_from: string; date_to: string } {
    const now = new Date();
    const first = new Date(now.getFullYear(), now.getMonth(), 1);
    const toIso = (d: Date) =>
        `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

    return { date_from: toIso(first), date_to: toIso(now) };
}

function moveItem<T>(list: T[], index: number, delta: -1 | 1): T[] {
    const target = index + delta;
    if (target < 0 || target >= list.length) {
        return list;
    }
    const next = [...list];
    const current = next[index];
    const swapped = next[target];
    if (current === undefined || swapped === undefined) {
        return list;
    }
    next[index] = swapped;
    next[target] = current;

    return next;
}

function downloadFromUrl(url: string, filename: string) {
    let href = url;
    try {
        const parsed = new URL(url);
        if (parsed.hostname === globalThis.window.location.hostname) {
            href = parsed.pathname + parsed.search;
        }
    } catch {
        // URL relatif: pakai apa adanya.
    }

    const anchor = document.createElement('a');
    anchor.href = href;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
}

export default function PivotBuilderPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const canView = can('pivot_report');
    const canRun = can('pivot_report.run');
    const canCreate = can('pivot_report.create');
    const canEdit = can('pivot_report.edit');
    const canDelete = can('pivot_report.delete');

    const range = useMemo(() => defaultRange(), []);

    const [dataset, setDataset] = useState('');
    const [rows, setRows] = useState<string[]>([]);
    const [columns, setColumns] = useState<string[]>([]);
    const [metrics, setMetrics] = useState<string[]>([]);
    const [filters, setFilters] = useState<PivotFilter[]>([]);
    const [dateFrom, setDateFrom] = useState(range.date_from);
    const [dateTo, setDateTo] = useState(range.date_to);

    const [result, setResult] = useState<PivotResult | null>(null);
    const [running, setRunning] = useState(false);
    const [runError, setRunError] = useState<string | null>(null);
    const [exporting, setExporting] = useState(false);

    const [definitionName, setDefinitionName] = useState('');
    const [definitionShared, setDefinitionShared] = useState(false);
    const [selectedDefinition, setSelectedDefinition] = useState('');
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [activeTab, setActiveTab] = useState('builder');

    const datasetsQuery = useQuery({
        queryKey: ['pivot-datasets'],
        queryFn: async () => {
            const { data } = await axios.get<{ data: PivotDataset[] }>(
                '/api/pivot-datasets',
            );

            return data.data;
        },
        enabled: canView,
    });

    const definitionsQuery = useQuery({
        queryKey: ['pivot-report-definitions'],
        queryFn: async () => {
            const { data } = await axios.get<DefinitionsResponse>(
                '/api/pivot-report-definitions',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
        enabled: canView,
    });

    const datasets = datasetsQuery.data ?? [];
    const activeDataset = datasets.find((d) => d.key === dataset) ?? null;
    const definitions = useMemo(
        () => definitionsQuery.data ?? [],
        [definitionsQuery.data],
    );

    const dimensionOptions = activeDataset?.dimensions ?? [];
    const metricOptions = activeDataset?.metrics ?? [];

    const dimensionLabel = (key: string) =>
        dimensionOptions.find((d) => d.key === key)?.label ?? key;
    const metricLabel = (key: string) =>
        metricOptions.find((m) => m.key === key)?.label ?? key;

    const usedDimensions = [...rows, ...columns];
    const availableDimensions = dimensionOptions.filter(
        (d) => !usedDimensions.includes(d.key),
    );
    const availableMetrics = metricOptions.filter(
        (m) => !metrics.includes(m.key),
    );

    const resetForDataset = (next: string) => {
        setDataset(next);
        setRows([]);
        setColumns([]);
        setMetrics([]);
        setFilters([]);
        setResult(null);
        setRunError(null);
    };

    const buildConfig = (): PivotConfig => ({
        dataset,
        rows,
        columns,
        metrics,
        filters,
        date_from: dateFrom,
        date_to: dateTo,
    });

    const isReady =
        dataset !== '' &&
        metrics.length > 0 &&
        dateFrom !== '' &&
        dateTo !== '' &&
        dateFrom <= dateTo;

    const runPreview = async () => {
        if (!isReady) {
            return;
        }
        setRunning(true);
        setRunError(null);
        try {
            const { data } = await axios.post<{ data: PivotResult }>(
                '/api/pivot-reports/run',
                buildConfig(),
            );
            setResult(data.data);
        } catch (error) {
            setResult(null);
            setRunError(apiErrorMessage(error, t('pivot_bi.preview_failed')));
        } finally {
            setRunning(false);
        }
    };

    const runExport = async () => {
        if (!isReady) {
            return;
        }
        setExporting(true);
        try {
            const { data } = await axios.post<{
                url: string;
                filename: string;
            }>('/api/pivot-reports/export', buildConfig());
            downloadFromUrl(data.url, data.filename);
            toast.success(t('pivot_bi.export_completed'));
        } catch (error) {
            toast.error(apiErrorMessage(error, t('pivot_bi.export_failed')));
        } finally {
            setExporting(false);
        }
    };

    const applyDefinition = (id: string) => {
        setSelectedDefinition(id);
        const found = definitions.find((d) => d.ulid === id);
        if (!found) {
            return;
        }
        setDataset(found.dataset);
        setRows(found.config.rows ?? []);
        setColumns(found.config.columns ?? []);
        setMetrics(found.config.metrics ?? []);
        setFilters(found.config.filters ?? []);
        if (found.config.date_from) {
            setDateFrom(found.config.date_from);
        }
        if (found.config.date_to) {
            setDateTo(found.config.date_to);
        }
        setDefinitionName(found.name);
        setDefinitionShared(found.is_shared);
        setResult(null);
        setRunError(null);
    };

    const saveDefinition = async () => {
        const name = definitionName.trim();
        if (name === '' || !isReady) {
            return;
        }
        setSaving(true);
        try {
            const payload = {
                name,
                dataset,
                is_shared: definitionShared,
                config: {
                    rows,
                    columns,
                    metrics,
                    filters,
                    date_from: dateFrom,
                    date_to: dateTo,
                },
            };
            const { data } = await axios.post<{ data: SavedDefinition }>(
                '/api/pivot-report-definitions',
                payload,
            );
            setSelectedDefinition(data.data.ulid);
            await definitionsQuery.refetch();
            toast.success(t('pivot_bi.definition_saved'));
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.definition_save_failed')),
            );
        } finally {
            setSaving(false);
        }
    };

    const deleteDefinition = async () => {
        if (selectedDefinition === '') {
            return;
        }
        setDeleting(true);
        try {
            await axios.delete(
                `/api/pivot-report-definitions/${selectedDefinition}`,
            );
            setSelectedDefinition('');
            setDefinitionName('');
            await definitionsQuery.refetch();
            toast.success(t('pivot_bi.definition_deleted'));
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.definition_delete_failed')),
            );
        } finally {
            setDeleting(false);
        }
    };

    const updateFilter = (index: number, patch: Partial<PivotFilter>) => {
        setFilters((current) =>
            current.map((f, i) => (i === index ? { ...f, ...patch } : f)),
        );
    };

    if (!canView) {
        return (
            <AppLayout
                breadcrumbs={[
                    { title: t('reports.breadcrumbGroup'), href: '#' },
                    {
                        title: t('pivot_bi.title'),
                        href: '/reports/pivot-builder',
                    },
                ]}
            >
                <Helmet>
                    <title>{t('pivot_bi.title')}</title>
                </Helmet>
                <div className="p-4">
                    <Card>
                        <CardContent className="py-8 text-center text-muted-foreground">
                            {t('pivot_bi.no_permission')}
                        </CardContent>
                    </Card>
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('reports.breadcrumbGroup'), href: '#' },
                { title: t('pivot_bi.title'), href: '/reports/pivot-builder' },
            ]}
        >
            <Helmet>
                <title>{t('pivot_bi.title')}</title>
            </Helmet>
            <div className="flex w-full min-w-0 flex-col gap-4 p-4">
                <PageHeader
                    title={t('pivot_bi.title')}
                    description={t('pivot_bi.description')}
                    actions={
                        canRun ? (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={runExport}
                                disabled={!isReady || exporting}
                            >
                                <Download className="mr-2 size-4" />
                                {exporting
                                    ? t('pivot_bi.exporting')
                                    : t('pivot_bi.export_excel')}
                            </Button>
                        ) : null
                    }
                />

                <Tabs
                    value={activeTab}
                    onValueChange={setActiveTab}
                    className="w-full min-w-0"
                >
                    <TabsList className="max-w-full">
                        <TabsTrigger value="builder">
                            {t('pivot_bi.tab_builder')}
                        </TabsTrigger>
                        <TabsTrigger value="schedules">
                            {t('pivot_bi.tab_schedules')}
                        </TabsTrigger>
                    </TabsList>

                    <TabsContent
                        value="builder"
                        className="mt-2 grid min-w-0 gap-4"
                    >
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('pivot_bi.config_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <div className="grid gap-4 md:grid-cols-3">
                                    <div className="grid gap-2">
                                        <Label>{t('pivot_bi.dataset')}</Label>
                                        {datasetsQuery.isLoading ? (
                                            <Skeleton className="h-8 w-full" />
                                        ) : (
                                            <Select
                                                value={dataset}
                                                onValueChange={resetForDataset}
                                            >
                                                <SelectTrigger
                                                    aria-label={t(
                                                        'pivot_bi.dataset',
                                                    )}
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'pivot_bi.dataset_placeholder',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {datasets.map((d) => (
                                                        <SelectItem
                                                            key={d.key}
                                                            value={d.key}
                                                        >
                                                            {d.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        )}
                                    </div>

                                    <FilterDatePicker
                                        id="pivot-date-from"
                                        label={{
                                            key: 'pivot_bi.date_from',
                                            fallback: 'Date from',
                                        }}
                                        value={dateFrom}
                                        onChange={(e) =>
                                            setDateFrom(e.target.value)
                                        }
                                        align="start"
                                    />

                                    <FilterDatePicker
                                        id="pivot-date-to"
                                        label={{
                                            key: 'pivot_bi.date_to',
                                            fallback: 'Date to',
                                        }}
                                        value={dateTo}
                                        onChange={(e) =>
                                            setDateTo(e.target.value)
                                        }
                                        align="start"
                                    />
                                </div>

                                {activeDataset && (
                                    <>
                                        <DimensionList
                                            title={t('pivot_bi.rows')}
                                            hint={t('pivot_bi.rows_hint', {
                                                max: String(MAX_ROW_DIMENSIONS),
                                            })}
                                            selected={rows}
                                            options={availableDimensions}
                                            labelOf={dimensionLabel}
                                            max={MAX_ROW_DIMENSIONS}
                                            addLabel={t(
                                                'pivot_bi.add_dimension',
                                            )}
                                            removeLabel={t('pivot_bi.remove')}
                                            moveUpLabel={t('pivot_bi.move_up')}
                                            moveDownLabel={t(
                                                'pivot_bi.move_down',
                                            )}
                                            onChange={setRows}
                                        />
                                        <DimensionList
                                            title={t('pivot_bi.columns')}
                                            hint={t('pivot_bi.columns_hint', {
                                                max: String(
                                                    MAX_COLUMN_DIMENSIONS,
                                                ),
                                            })}
                                            selected={columns}
                                            options={availableDimensions}
                                            labelOf={dimensionLabel}
                                            max={MAX_COLUMN_DIMENSIONS}
                                            addLabel={t(
                                                'pivot_bi.add_dimension',
                                            )}
                                            removeLabel={t('pivot_bi.remove')}
                                            moveUpLabel={t('pivot_bi.move_up')}
                                            moveDownLabel={t(
                                                'pivot_bi.move_down',
                                            )}
                                            onChange={setColumns}
                                        />
                                        <DimensionList
                                            title={t('pivot_bi.metrics')}
                                            hint={t('pivot_bi.metrics_hint', {
                                                max: String(MAX_METRICS),
                                            })}
                                            selected={metrics}
                                            options={availableMetrics}
                                            labelOf={metricLabel}
                                            max={MAX_METRICS}
                                            addLabel={t('pivot_bi.add_metric')}
                                            removeLabel={t('pivot_bi.remove')}
                                            moveUpLabel={t('pivot_bi.move_up')}
                                            moveDownLabel={t(
                                                'pivot_bi.move_down',
                                            )}
                                            onChange={setMetrics}
                                        />

                                        <div className="grid gap-2">
                                            <div className="flex items-center justify-between">
                                                <Label>
                                                    {t('pivot_bi.filters')}
                                                </Label>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={
                                                        filters.length >=
                                                            MAX_FILTERS ||
                                                        dimensionOptions.length ===
                                                            0
                                                    }
                                                    onClick={() =>
                                                        setFilters(
                                                            (current) => [
                                                                ...current,
                                                                {
                                                                    dimension:
                                                                        dimensionOptions[0]
                                                                            ?.key ??
                                                                        '',
                                                                    value: '',
                                                                },
                                                            ],
                                                        )
                                                    }
                                                >
                                                    <Plus className="mr-1 size-4" />
                                                    {t('pivot_bi.add_filter')}
                                                </Button>
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                {t('pivot_bi.filters_hint', {
                                                    max: String(MAX_FILTERS),
                                                })}
                                            </p>
                                            {filters.map((filter, index) => (
                                                <div
                                                    key={`filter-${index}`}
                                                    className="grid gap-2 md:grid-cols-[1fr_1fr_auto]"
                                                >
                                                    <Select
                                                        value={filter.dimension}
                                                        onValueChange={(
                                                            value,
                                                        ) =>
                                                            updateFilter(
                                                                index,
                                                                {
                                                                    dimension:
                                                                        value,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <SelectTrigger
                                                            aria-label={t(
                                                                'pivot_bi.filter_dimension',
                                                            )}
                                                        >
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {dimensionOptions.map(
                                                                (d) => (
                                                                    <SelectItem
                                                                        key={
                                                                            d.key
                                                                        }
                                                                        value={
                                                                            d.key
                                                                        }
                                                                    >
                                                                        {
                                                                            d.label
                                                                        }
                                                                    </SelectItem>
                                                                ),
                                                            )}
                                                        </SelectContent>
                                                    </Select>
                                                    <Input
                                                        aria-label={t(
                                                            'pivot_bi.filter_value',
                                                        )}
                                                        placeholder={t(
                                                            'pivot_bi.filter_value',
                                                        )}
                                                        value={filter.value}
                                                        onChange={(e) =>
                                                            updateFilter(
                                                                index,
                                                                {
                                                                    value: e
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                    />
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t(
                                                            'pivot_bi.remove',
                                                        )}
                                                        onClick={() =>
                                                            setFilters(
                                                                (current) =>
                                                                    current.filter(
                                                                        (
                                                                            _,
                                                                            i,
                                                                        ) =>
                                                                            i !==
                                                                            index,
                                                                    ),
                                                            )
                                                        }
                                                    >
                                                        <X className="size-4" />
                                                    </Button>
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}

                                <div className="flex flex-wrap items-center gap-2">
                                    {canRun && (
                                        <Button
                                            type="button"
                                            onClick={runPreview}
                                            disabled={!isReady || running}
                                        >
                                            <Play className="mr-2 size-4" />
                                            {running
                                                ? t('pivot_bi.running')
                                                : t('pivot_bi.preview')}
                                        </Button>
                                    )}
                                    {!isReady && dataset !== '' && (
                                        <span className="text-sm text-muted-foreground">
                                            {t('pivot_bi.not_ready')}
                                        </span>
                                    )}
                                </div>
                            </CardContent>
                        </Card>

                        {(canCreate || canEdit || canDelete) &&
                            activeDataset && (
                                <Card>
                                    <CardHeader>
                                        <CardTitle>
                                            {t('pivot_bi.definitions_title')}
                                        </CardTitle>
                                    </CardHeader>
                                    <CardContent className="grid gap-4 md:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label>
                                                {t(
                                                    'pivot_bi.saved_definitions',
                                                )}
                                            </Label>
                                            <Select
                                                value={selectedDefinition}
                                                onValueChange={applyDefinition}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={t(
                                                            'pivot_bi.saved_definitions_placeholder',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {definitions.map((d) => (
                                                        <SelectItem
                                                            key={d.ulid}
                                                            value={d.ulid}
                                                        >
                                                            {d.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="pivot-definition-name">
                                                {t('pivot_bi.definition_name')}
                                            </Label>
                                            <Input
                                                id="pivot-definition-name"
                                                value={definitionName}
                                                maxLength={120}
                                                onChange={(e) =>
                                                    setDefinitionName(
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>

                                        <div className="flex items-center gap-2">
                                            <Switch
                                                id="pivot-definition-shared"
                                                checked={definitionShared}
                                                onCheckedChange={
                                                    setDefinitionShared
                                                }
                                            />
                                            <Label htmlFor="pivot-definition-shared">
                                                {t('pivot_bi.shared')}
                                            </Label>
                                        </div>

                                        <div className="flex flex-wrap gap-2 md:col-span-2">
                                            {canCreate && (
                                                <Button
                                                    type="button"
                                                    onClick={saveDefinition}
                                                    disabled={
                                                        saving ||
                                                        !isReady ||
                                                        definitionName.trim() ===
                                                            ''
                                                    }
                                                >
                                                    <Save className="mr-2 size-4" />
                                                    {t(
                                                        'pivot_bi.save_definition',
                                                    )}
                                                </Button>
                                            )}
                                            {canEdit &&
                                                selectedDefinition !== '' && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        disabled={
                                                            saving || !isReady
                                                        }
                                                        onClick={saveDefinition}
                                                    >
                                                        {t(
                                                            'pivot_bi.update_definition',
                                                        )}
                                                    </Button>
                                                )}
                                            {canDelete &&
                                                selectedDefinition !== '' && (
                                                    <Button
                                                        type="button"
                                                        variant="destructive-soft"
                                                        disabled={deleting}
                                                        onClick={
                                                            deleteDefinition
                                                        }
                                                    >
                                                        <Trash2 className="mr-2 size-4" />
                                                        {t(
                                                            'pivot_bi.delete_definition',
                                                        )}
                                                    </Button>
                                                )}
                                        </div>
                                    </CardContent>
                                </Card>
                            )}

                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('pivot_bi.preview_title')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                {running && (
                                    <div
                                        className="grid gap-2"
                                        role="status"
                                        aria-live="polite"
                                    >
                                        <span className="sr-only">
                                            {t('pivot_bi.running')}
                                        </span>
                                        <Skeleton className="h-8 w-full" />
                                        <Skeleton className="h-8 w-full" />
                                        <Skeleton className="h-8 w-full" />
                                    </div>
                                )}

                                {!running && runError && (
                                    <PageBanner
                                        tone="destructive"
                                        title={runError}
                                    />
                                )}

                                {!running && !runError && !result && (
                                    <p className="py-8 text-center text-sm text-muted-foreground">
                                        {canRun
                                            ? t('pivot_bi.empty_prompt')
                                            : t('pivot_bi.no_run_permission')}
                                    </p>
                                )}

                                {!running && !runError && result && (
                                    <PivotPreviewTable
                                        result={result}
                                        metricKeys={metrics}
                                        metricLabel={metricLabel}
                                        rowsHeading={rows
                                            .map((k) => dimensionLabel(k))
                                            .join(' / ')}
                                        emptyLabel={t('pivot_bi.no_rows')}
                                        totalLabel={t('pivot_bi.total')}
                                        columnsEmptyLabel={t(
                                            'pivot_bi.columns_none',
                                        )}
                                    />
                                )}

                                {filters.length > 0 && (
                                    <div className="mt-3 flex flex-wrap gap-1">
                                        {filters.map((f, i) => (
                                            <Badge
                                                key={`badge-${i}`}
                                                variant="secondary"
                                            >
                                                {dimensionLabel(f.dimension)}:{' '}
                                                {f.value}
                                            </Badge>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="schedules" className="mt-2 min-w-0">
                        <PivotSchedulesPanel definitions={definitions} />
                    </TabsContent>
                </Tabs>
            </div>
        </AppLayout>
    );
}

type DimensionListProps = {
    title: string;
    hint: string;
    selected: string[];
    options: CatalogEntry[];
    labelOf: (key: string) => string;
    max: number;
    addLabel: string;
    removeLabel: string;
    moveUpLabel: string;
    moveDownLabel: string;
    onChange: (next: string[]) => void;
};

/**
 * Daftar pilihan terurut (dimensi/metrik). Tambah lewat Select, ubah urutan, dan hapus.
 * Batas maksimal dan pilihan yang sudah dipakai disaring di sini (backend tetap memvalidasi).
 */
function DimensionList({
    title,
    hint,
    selected,
    options,
    labelOf,
    max,
    addLabel,
    removeLabel,
    moveUpLabel,
    moveDownLabel,
    onChange,
}: Readonly<DimensionListProps>) {
    const canAdd = selected.length < max && options.length > 0;

    return (
        <div className="grid gap-2">
            <div className="flex items-center justify-between gap-2">
                <Label>{title}</Label>
                <span className="text-xs text-muted-foreground">{hint}</span>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                {selected.map((key, index) => (
                    <div
                        key={key}
                        className="flex items-center gap-1 rounded-full bg-secondary px-2 py-1 text-sm"
                    >
                        <span>{labelOf(key)}</span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-6"
                            aria-label={moveUpLabel}
                            disabled={index === 0}
                            onClick={() =>
                                onChange(moveItem(selected, index, -1))
                            }
                        >
                            <ArrowUp className="size-3" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-6"
                            aria-label={moveDownLabel}
                            disabled={index === selected.length - 1}
                            onClick={() =>
                                onChange(moveItem(selected, index, 1))
                            }
                        >
                            <ArrowDown className="size-3" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-6"
                            aria-label={removeLabel}
                            onClick={() =>
                                onChange(selected.filter((k) => k !== key))
                            }
                        >
                            <X className="size-3" />
                        </Button>
                    </div>
                ))}

                {canAdd && (
                    <Select
                        value=""
                        onValueChange={(value) =>
                            onChange([...selected, value])
                        }
                    >
                        <SelectTrigger className="w-56" aria-label={addLabel}>
                            <SelectValue placeholder={addLabel} />
                        </SelectTrigger>
                        <SelectContent>
                            {options.map((option) => (
                                <SelectItem key={option.key} value={option.key}>
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
            </div>
        </div>
    );
}

type PivotPreviewTableProps = {
    result: PivotResult;
    metricKeys: string[];
    metricLabel: (key: string) => string;
    rowsHeading: string;
    emptyLabel: string;
    totalLabel: string;
    columnsEmptyLabel: string;
};

/**
 * Tabel pratinjau. Dengan dimensi kolom: satu kolom per (kolom x metrik). Tanpa: satu kolom per metrik.
 */
function PivotPreviewTable({
    result,
    metricKeys,
    metricLabel,
    rowsHeading,
    emptyLabel,
    totalLabel,
    columnsEmptyLabel,
}: Readonly<PivotPreviewTableProps>) {
    const hasColumns = result.columns.length > 0;

    if (result.rows.length === 0) {
        return (
            <p className="py-8 text-center text-sm text-muted-foreground">
                {emptyLabel}
            </p>
        );
    }

    const cellValue = (rowKey: string, colKey: string, metric: string) =>
        result.cells.find((c) => c.row_key === rowKey && c.col_key === colKey)
            ?.metrics[metric] ?? '-';

    return (
        <>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{rowsHeading || totalLabel}</TableHead>
                        {hasColumns ? (
                            result.columns.map((col) =>
                                metricKeys.map((m) => (
                                    <TableHead
                                        key={`${col.key}-${m}`}
                                        className="text-right"
                                    >
                                        {col.label} · {metricLabel(m)}
                                    </TableHead>
                                )),
                            )
                        ) : (
                            <>
                                {metricKeys.map((m) => (
                                    <TableHead key={m} className="text-right">
                                        {metricLabel(m)}
                                    </TableHead>
                                ))}
                            </>
                        )}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {result.rows.map((row) => (
                        <TableRow key={row.key}>
                            <TableCell className="font-medium">
                                {row.label}
                            </TableCell>
                            {hasColumns ? (
                                result.columns.map((col) =>
                                    metricKeys.map((m) => (
                                        <TableCell
                                            key={`${row.key}-${col.key}-${m}`}
                                            className="text-right tabular-nums"
                                        >
                                            {formatNumber(
                                                cellValue(row.key, col.key, m),
                                            )}
                                        </TableCell>
                                    )),
                                )
                            ) : (
                                <>
                                    {metricKeys.map((m) => (
                                        <TableCell
                                            key={`${row.key}-${m}`}
                                            className="text-right tabular-nums"
                                        >
                                            {formatNumber(
                                                cellValue(row.key, '*', m),
                                            )}
                                        </TableCell>
                                    ))}
                                </>
                            )}
                        </TableRow>
                    ))}
                    {!hasColumns && (
                        <TableRow className="font-semibold">
                            <TableCell>{totalLabel}</TableCell>
                            {metricKeys.map((m) => (
                                <TableCell
                                    key={`total-${m}`}
                                    className="text-right tabular-nums"
                                >
                                    {formatNumber(result.totals[m] ?? '-')}
                                </TableCell>
                            ))}
                        </TableRow>
                    )}
                </TableBody>
            </Table>
            {hasColumns && (
                <p className="mt-2 text-xs text-muted-foreground">
                    {columnsEmptyLabel}
                </p>
            )}
        </>
    );
}
