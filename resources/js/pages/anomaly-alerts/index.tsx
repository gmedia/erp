'use client';

import {
    AnomalyAlertDetailDialog,
    anomalySeverityVariant,
    anomalyStatusVariant,
    anomalySubjectTypeLabel,
    type AnomalyAlert,
    type AnomalyResolutionPayload,
} from '@/components/anomaly-alerts/AnomalyAlertDetailDialog';
import { DataTable } from '@/components/common/DataTableCore';
import { KpiCard } from '@/components/common/KpiCard';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatDateTime } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { AlertTriangle, CheckCircle2, Clock, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const API = '/api/anomaly-alerts';
const ALL = 'all';
const STATUSES = ['open', 'acknowledged', 'resolved', 'dismissed'] as const;
const SEVERITIES = ['critical', 'high', 'medium', 'low'] as const;
const RULES = [
    'DUPLICATE_SUPPLIER_BILL',
    'OFF_HOURS_MANUAL_JOURNAL',
    'UNIT_PRICE_SPIKE',
    'SPLIT_PAYMENT_THRESHOLD',
] as const;
const noop = () => undefined;

type T = (key: string, params?: Record<string, string>) => string;
const ui = (t: T, key: string, params?: Record<string, string>) =>
    t(`anomaly_alert.ui.${key}`, params);

interface AlertListResponse {
    data: AnomalyAlert[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

interface ScanResult {
    scanned_rules: number;
    created_count: number;
    open_count: number;
}

async function fetchAlertTotal(
    params: Record<string, string | number>,
): Promise<number> {
    const response = await axios.get(API, {
        params: { ...params, per_page: 1 },
    });

    return (response.data as { meta?: { total?: number } }).meta?.total ?? 0;
}

function countText(value: number | undefined): string {
    return value === undefined ? '—' : String(value);
}

export default function AnomalyAlertsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [statusFilter, setStatusFilter] = useState<string>(ALL);
    const [severityFilter, setSeverityFilter] = useState<string>(ALL);
    const [ruleFilter, setRuleFilter] = useState<string>(ALL);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const [lookbackDays, setLookbackDays] = useState('30');
    const [selectedAlert, setSelectedAlert] = useState<AnomalyAlert | null>(
        null,
    );

    const openCount = useQuery({
        queryKey: ['anomaly-alert-count', 'open'],
        queryFn: () => fetchAlertTotal({ status: 'open' }),
    });
    const highCount = useQuery({
        queryKey: ['anomaly-alert-count', 'high'],
        queryFn: () => fetchAlertTotal({ severity: 'high' }),
    });
    const criticalCount = useQuery({
        queryKey: ['anomaly-alert-count', 'critical'],
        queryFn: () => fetchAlertTotal({ severity: 'critical' }),
    });
    const acknowledgedCount = useQuery({
        queryKey: ['anomaly-alert-count', 'acknowledged'],
        queryFn: () => fetchAlertTotal({ status: 'acknowledged' }),
    });
    const resolvedCount = useQuery({
        queryKey: ['anomaly-alert-count', 'resolved'],
        queryFn: () => fetchAlertTotal({ status: 'resolved' }),
    });

    const listParams: Record<string, string | number> = {
        page,
        per_page: perPage,
    };

    if (statusFilter !== ALL) listParams.status = statusFilter;
    if (severityFilter !== ALL) listParams.severity = severityFilter;
    if (ruleFilter !== ALL) listParams.rule_code = ruleFilter;

    const listQuery = useQuery<AlertListResponse>({
        queryKey: [
            'anomaly-alerts',
            page,
            perPage,
            statusFilter,
            severityFilter,
            ruleFilter,
        ],
        queryFn: async () => {
            const response = await axios.get(API, { params: listParams });

            return response.data as AlertListResponse;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: ['anomaly-alerts'] });
        void queryClient.invalidateQueries({
            queryKey: ['anomaly-alert-count'],
        });
    };

    const scanMutation = useMutation({
        mutationFn: async (days: number) => {
            const response = await axios.post(`${API}/scan`, {
                lookback_days: days,
            });

            return response.data as ScanResult;
        },
        onSuccess: (result, days) => {
            toast.success(
                ui(t, 'toast.scan_success', {
                    days: String(days),
                    rules: String(result.scanned_rules),
                    created: String(result.created_count),
                    open: String(result.open_count),
                }),
            );
            invalidate();
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.scan_failed')),
    });

    const resolveMutation = useMutation({
        mutationFn: async ({
            alert,
            payload,
        }: {
            alert: AnomalyAlert;
            payload: AnomalyResolutionPayload;
        }) => {
            const response = await axios.post(
                `${API}/${alert.ulid}/resolve`,
                payload,
            );

            return response.data as { data: AnomalyAlert };
        },
        onSuccess: () => {
            toast.success(ui(t, 'toast.resolve_success'));
            invalidate();
            setSelectedAlert(null);
        },
        onError: (error) =>
            handleApiError(error, ui(t, 'toast.resolve_failed')),
    });

    const handleScan = () => {
        const parsed = Number.parseInt(lookbackDays, 10);
        const days = Number.isFinite(parsed)
            ? Math.min(90, Math.max(1, parsed))
            : 30;

        setLookbackDays(String(days));
        scanMutation.mutate(days);
    };

    const updateStatusFilter = (value: string) => {
        setStatusFilter(value);
        setPage(1);
    };

    const updateSeverityFilter = (value: string) => {
        setSeverityFilter(value);
        setPage(1);
    };

    const updateRuleFilter = (value: string) => {
        setRuleFilter(value);
        setPage(1);
    };

    const resetFilters = () => {
        setStatusFilter(ALL);
        setSeverityFilter(ALL);
        setRuleFilter(ALL);
        setPage(1);
    };

    const filtersAreDefault =
        statusFilter === ALL && severityFilter === ALL && ruleFilter === ALL;

    const columns: ColumnDef<AnomalyAlert>[] = [
        {
            id: 'rule',
            header: () => ui(t, 'column.rule'),
            cell: ({ row }) => {
                const alert = row.original;

                return (
                    <div className="min-w-0 space-y-0.5">
                        <p className="font-medium">
                            {t(`anomaly_alert.rule.${alert.rule_code}`)}
                        </p>
                        <p
                            className="max-w-md truncate text-xs text-muted-foreground"
                            title={alert.summary}
                        >
                            {alert.summary}
                        </p>
                    </div>
                );
            },
            meta: { mobile: 'title' },
        },
        {
            id: 'subject',
            header: () => ui(t, 'column.subject'),
            cell: ({ row }) => (
                <span className="text-sm">
                    {row.original.subject_reference ??
                        anomalySubjectTypeLabel(t, row.original.subject_type)}
                </span>
            ),
            meta: { mobile: 'subtitle' },
        },
        {
            id: 'severity',
            header: () => ui(t, 'column.severity'),
            cell: ({ row }) => (
                <Badge variant={anomalySeverityVariant(row.original.severity)}>
                    {t(`anomaly_alert.severity.${row.original.severity}`)}
                </Badge>
            ),
            meta: { mobile: 'badge' },
        },
        {
            id: 'status',
            header: () => ui(t, 'column.status'),
            cell: ({ row }) => (
                <Badge variant={anomalyStatusVariant(row.original.status)}>
                    {t(`anomaly_alert.status.${row.original.status}`)}
                </Badge>
            ),
            meta: { mobile: 'badge' },
        },
        {
            id: 'detected_at',
            header: () => ui(t, 'column.detected'),
            cell: ({ row }) => (
                <span className="text-sm whitespace-nowrap text-muted-foreground tabular-nums">
                    {formatDateTime(row.original.detected_at, {
                        fallback: '—',
                    })}
                </span>
            ),
            meta: {
                mobile: 'detail',
                mobileLabel: ui(t, 'column.detected'),
            },
        },
        { id: 'actions', enableHiding: false, size: 56 },
    ];

    const meta = listQuery.data?.meta;
    const alerts = listQuery.data?.data ?? [];
    const pagination = {
        page: meta?.current_page ?? page,
        per_page: meta?.per_page ?? perPage,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from:
            meta && meta.total > 0
                ? (meta.current_page - 1) * meta.per_page + 1
                : 0,
        to: meta ? Math.min(meta.current_page * meta.per_page, meta.total) : 0,
    };
    const highCritical =
        highCount.data === undefined || criticalCount.data === undefined
            ? undefined
            : highCount.data + criticalCount.data;

    return (
        <>
            <Helmet>
                <title>{ui(t, 'title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    {
                        title: t('menu.anomaly_alerts'),
                        href: '/anomaly-alerts',
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={ui(t, 'title')}
                        description={ui(t, 'description')}
                        actions={
                            can('anomaly_alert.scan') ? (
                                <div className="flex items-center gap-2">
                                    <div className="flex items-center gap-1.5">
                                        <Input
                                            id="anomaly-lookback"
                                            type="number"
                                            min={1}
                                            max={90}
                                            value={lookbackDays}
                                            onChange={(event) =>
                                                setLookbackDays(
                                                    event.target.value,
                                                )
                                            }
                                            aria-label={ui(t, 'lookback_label')}
                                            className="w-20"
                                            data-testid="anomaly-lookback"
                                        />
                                        <span className="text-sm text-muted-foreground">
                                            {t('common.days')}
                                        </span>
                                    </div>
                                    <Button
                                        onClick={handleScan}
                                        disabled={scanMutation.isPending}
                                        data-testid="anomaly-scan-button"
                                    >
                                        {ui(
                                            t,
                                            scanMutation.isPending
                                                ? 'scanning'
                                                : 'scan_button',
                                        )}
                                    </Button>
                                </div>
                            ) : undefined
                        }
                    />

                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <KpiCard
                            title={ui(t, 'kpi.open')}
                            icon={AlertTriangle}
                            iconColor="text-destructive-foreground"
                            formattedValue={countText(openCount.data)}
                            testId="anomaly-kpi-open"
                        />
                        <KpiCard
                            title={ui(t, 'kpi.high_critical')}
                            icon={ShieldAlert}
                            iconColor="text-warning"
                            formattedValue={countText(highCritical)}
                            testId="anomaly-kpi-high-critical"
                        />
                        <KpiCard
                            title={ui(t, 'kpi.acknowledged')}
                            icon={Clock}
                            iconColor="text-info"
                            formattedValue={countText(acknowledgedCount.data)}
                            testId="anomaly-kpi-acknowledged"
                        />
                        <KpiCard
                            title={ui(t, 'kpi.resolved')}
                            icon={CheckCircle2}
                            iconColor="text-success"
                            formattedValue={countText(resolvedCount.data)}
                            testId="anomaly-kpi-resolved"
                        />
                    </div>

                    <section
                        className="grid gap-3 rounded-xl bg-card p-3 sm:grid-cols-2 lg:grid-cols-4"
                        data-testid="anomaly-filters"
                    >
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="anomaly-filter-status">
                                {ui(t, 'filter.status')}
                            </Label>
                            <Select
                                value={statusFilter}
                                onValueChange={updateStatusFilter}
                            >
                                <SelectTrigger
                                    id="anomaly-filter-status"
                                    aria-label={ui(t, 'filter.status')}
                                    data-testid="anomaly-filter-status"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {ui(t, 'filter.all_statuses')}
                                    </SelectItem>
                                    {STATUSES.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {t(
                                                `anomaly_alert.status.${status}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="anomaly-filter-severity">
                                {ui(t, 'filter.severity')}
                            </Label>
                            <Select
                                value={severityFilter}
                                onValueChange={updateSeverityFilter}
                            >
                                <SelectTrigger
                                    id="anomaly-filter-severity"
                                    aria-label={ui(t, 'filter.severity')}
                                    data-testid="anomaly-filter-severity"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {ui(t, 'filter.all_severities')}
                                    </SelectItem>
                                    {SEVERITIES.map((severity) => (
                                        <SelectItem
                                            key={severity}
                                            value={severity}
                                        >
                                            {t(
                                                `anomaly_alert.severity.${severity}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="anomaly-filter-rule">
                                {ui(t, 'filter.rule')}
                            </Label>
                            <Select
                                value={ruleFilter}
                                onValueChange={updateRuleFilter}
                            >
                                <SelectTrigger
                                    id="anomaly-filter-rule"
                                    aria-label={ui(t, 'filter.rule')}
                                    data-testid="anomaly-filter-rule"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {ui(t, 'filter.all_rules')}
                                    </SelectItem>
                                    {RULES.map((rule) => (
                                        <SelectItem key={rule} value={rule}>
                                            {t(`anomaly_alert.rule.${rule}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="flex items-end">
                            <Button
                                variant="secondary"
                                onClick={resetFilters}
                                disabled={filtersAreDefault}
                                data-testid="anomaly-filter-reset"
                            >
                                {ui(t, 'filter.reset')}
                            </Button>
                        </div>
                    </section>

                    <div className="min-w-0 rounded-xl bg-card p-2">
                        <DataTable<AnomalyAlert>
                            columns={columns}
                            data={alerts}
                            pagination={pagination}
                            onPageChange={setPage}
                            onPageSizeChange={(nextPerPage) => {
                                setPerPage(nextPerPage);
                                setPage(1);
                            }}
                            onSearchChange={noop}
                            onFilterChange={noop}
                            onResetFilters={noop}
                            isLoading={listQuery.isLoading}
                            hideToolbar
                            emptyState={ui(
                                t,
                                listQuery.isLoading
                                    ? 'loading'
                                    : listQuery.isError
                                      ? 'load_error'
                                      : 'empty',
                            )}
                            onView={(alert) => setSelectedAlert(alert)}
                        />
                    </div>
                </div>
            </AppLayout>
            {selectedAlert ? (
                <AnomalyAlertDetailDialog
                    key={selectedAlert.ulid}
                    alert={selectedAlert}
                    canResolve={can('anomaly_alert.resolve')}
                    isSaving={resolveMutation.isPending}
                    onClose={() => setSelectedAlert(null)}
                    onSubmit={(payload) =>
                        resolveMutation.mutate({
                            alert: selectedAlert,
                            payload,
                        })
                    }
                />
            ) : null}
        </>
    );
}
