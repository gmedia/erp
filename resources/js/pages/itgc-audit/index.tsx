'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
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
import { createTextColumn } from '@/utils/columns';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { formatDate, formatDateTime, formatNumber } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Download, Plus, RefreshCw } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const API = '/api/itgc-audit';
const FISCAL_YEARS_API = '/api/fiscal-years';
const PER_PAGE = 15;
const CONTROL_CODES = ['AC-01', 'AC-02', 'CM-01', 'OP-01', 'BC-01'] as const;
const SOD_RULES = [
    'SOD-P2P-01',
    'SOD-P2P-02',
    'SOD-R2R-01',
    'SOD-O2C-01',
    'SOD-MFG-01',
] as const;
const noop = () => undefined;

type ControlCode = (typeof CONTROL_CODES)[number];
type Translate = (key: string, params?: Record<string, string>) => string;

const tr = (t: Translate, key: string, params?: Record<string, string>) =>
    t(`itgc_audit.ui.${key}`, params);

interface ItgcControlSummary {
    name: string;
    status: string;
    findings_count: number;
}

interface ItgcControlsSummary {
    summary?: {
        pass?: number;
        warning?: number;
    };
    'AC-01'?: ItgcControlSummary;
    'AC-02'?: ItgcControlSummary;
    'CM-01'?: ItgcControlSummary;
    'OP-01'?: ItgcControlSummary;
    'BC-01'?: ItgcControlSummary;
}

interface ItgcAuditPackage {
    id: number;
    ulid: string;
    company_id: number;
    fiscal_year_id: number;
    period_start: string | null;
    period_end: string | null;
    package_code: string;
    status: string;
    controls_summary_json: ItgcControlsSummary | null;
    manifest_sha256: string;
    archive_size_bytes: number;
    generated_by: number | null;
    generated_at: string | null;
    created_at: string | null;
    updated_at: string | null;
}

interface ItgcAuditListResponse {
    data: ItgcAuditPackage[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

interface FiscalYearOption {
    id: number;
    name: string;
    start_date?: string | null;
    end_date?: string | null;
    status?: string | null;
}

interface FiscalYearsResponse {
    data: FiscalYearOption[];
    meta?: {
        preferred_fiscal_year_id?: number | null;
    };
}

function controlSummary(
    pkg: ItgcAuditPackage | null | undefined,
    code: ControlCode,
): ItgcControlSummary | undefined {
    return pkg?.controls_summary_json?.[code];
}

function controlStatusVariant(status: string | undefined): BadgeVariant {
    if (status === 'pass') return 'success';
    if (status === 'warning') return 'warning';
    if (status === 'failed') return 'destructive-soft';
    return 'outline';
}

function packageStatusVariant(status: string): BadgeVariant {
    if (status === 'completed') return 'success';
    if (status === 'generating') return 'warning';
    if (status === 'failed') return 'destructive-soft';
    return 'outline';
}

function packageStatusKey(
    status: string,
): 'completed' | 'generating' | 'failed' | 'unknown' {
    if (
        status === 'completed' ||
        status === 'generating' ||
        status === 'failed'
    ) {
        return status;
    }
    return 'unknown';
}

function controlStatusKey(
    status: string | undefined,
): 'pass' | 'warning' | 'unknown' {
    if (status === 'pass' || status === 'warning') return status;
    return 'unknown';
}

function packageFindings(pkg: ItgcAuditPackage): {
    total: number;
    sod: number;
} {
    const summary = pkg.controls_summary_json;
    let total = 0;
    for (const code of CONTROL_CODES) {
        total += summary?.[code]?.findings_count ?? 0;
    }
    return { total, sod: summary?.['AC-02']?.findings_count ?? 0 };
}

function formatBytes(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    const exponent = Math.min(
        Math.floor(Math.log(bytes) / Math.log(1024)),
        units.length - 1,
    );
    const value = bytes / 1024 ** exponent;
    return `${formatNumber(value, { maximumFractionDigits: exponent === 0 ? 0 : 1 })} ${units[exponent]}`;
}

function shortSha(sha: string | null | undefined): string {
    if (!sha) return '—';
    if (sha.length <= 20) return sha;
    return `${sha.slice(0, 12)}…${sha.slice(-8)}`;
}

function formatPeriod(
    pkg: Pick<ItgcAuditPackage, 'period_start' | 'period_end'>,
): string {
    const start = formatDate(pkg.period_start, { fallback: '—' });
    const end = formatDate(pkg.period_end, { fallback: '—' });
    return `${start} – ${end}`;
}

async function fetchFiscalYears(): Promise<FiscalYearsResponse> {
    const response = await axios.get(FISCAL_YEARS_API, {
        params: { per_page: 100 },
    });
    const payload = response.data as Partial<FiscalYearsResponse>;

    return {
        data: Array.isArray(payload.data) ? payload.data : [],
        meta: payload.meta,
    };
}

function ControlCard({
    code,
    summary,
    t,
}: Readonly<{
    code: ControlCode;
    summary?: ItgcControlSummary;
    t: Translate;
}>) {
    return (
        <Card
            className="min-w-0 gap-3 py-4"
            data-testid={`itgc-audit-control-${code}`}
        >
            <CardHeader className="gap-1 px-4">
                <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-xs font-medium text-muted-foreground">
                        {code}
                    </span>
                    <Badge variant={controlStatusVariant(summary?.status)}>
                        {tr(
                            t,
                            `controls.status.${controlStatusKey(summary?.status)}`,
                        )}
                    </Badge>
                </div>
                <CardTitle className="text-sm leading-snug font-semibold">
                    {tr(t, `control.${code}.name`)}
                </CardTitle>
                <CardDescription className="text-xs leading-snug">
                    {tr(t, `control.${code}.description`)}
                </CardDescription>
            </CardHeader>
            <CardContent className="px-4">
                <div className="flex items-baseline justify-between gap-2">
                    <span className="text-xs text-muted-foreground">
                        {tr(t, 'controls.findings')}
                    </span>
                    <span className="text-right text-sm font-semibold tabular-nums">
                        {summary
                            ? formatNumber(summary.findings_count, {
                                  maximumFractionDigits: 0,
                              })
                            : '—'}
                    </span>
                </div>
            </CardContent>
        </Card>
    );
}

function GenerateDialog({
    onClose,
    onGenerated,
}: Readonly<{
    onClose: () => void;
    onGenerated: (pkg: ItgcAuditPackage) => void;
}>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [fiscalYearId, setFiscalYearId] = useState('');
    const [periodStart, setPeriodStart] = useState('');
    const [periodEnd, setPeriodEnd] = useState('');
    const [periodError, setPeriodError] = useState<string | null>(null);

    const fiscalYearsQuery = useQuery<FiscalYearsResponse>({
        queryKey: ['itgc-audit-fiscal-years'],
        queryFn: fetchFiscalYears,
    });

    const fiscalYears = useMemo(
        () => fiscalYearsQuery.data?.data ?? [],
        [fiscalYearsQuery.data?.data],
    );
    const preferredFiscalYearId =
        fiscalYearsQuery.data?.meta?.preferred_fiscal_year_id ?? null;

    useEffect(() => {
        if (fiscalYearId !== '' || fiscalYears.length === 0) return;
        const preferred = fiscalYears.find(
            (fy) => fy.id === preferredFiscalYearId,
        );
        const match = preferred ?? fiscalYears[0];
        if (match) {
            setFiscalYearId(String(match.id));
        }
    }, [fiscalYearId, fiscalYears, preferredFiscalYearId]);

    const selectedFiscalYear = fiscalYears.find(
        (fy) => String(fy.id) === fiscalYearId,
    );

    const generateMutation = useMutation({
        mutationFn: async () => {
            const payload: Record<string, string | number> = {
                fiscal_year_id: Number(fiscalYearId),
            };
            if (periodStart) payload.period_start = periodStart;
            if (periodEnd) payload.period_end = periodEnd;

            const response = await axios.post(`${API}/generate`, payload);

            return response.data.data as ItgcAuditPackage;
        },
        onSuccess: (pkg) => {
            void queryClient.invalidateQueries({
                queryKey: ['itgc-audit-packages'],
            });
            toast.success(tr(t, 'toast.generated'));
            onGenerated(pkg);
            onClose();
        },
        onError: (error) =>
            handleApiError(error, tr(t, 'toast.generate_failed')),
    });

    const submit = () => {
        if (!fiscalYearId) return;
        if (periodStart && periodEnd && periodEnd < periodStart) {
            setPeriodError(tr(t, 'generate.period_invalid'));
            return;
        }
        setPeriodError(null);
        generateMutation.mutate();
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-lg"
                data-testid="itgc-audit-generate-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{tr(t, 'generate.title')}</DialogTitle>
                    <DialogDescription>
                        {tr(t, 'generate.description')}
                    </DialogDescription>
                </DialogHeader>
                <div className="min-w-0 space-y-4">
                    <div className="min-w-0 space-y-1.5">
                        <Label htmlFor="itgc-audit-generate-fiscal-year">
                            {tr(t, 'generate.fiscal_year')}
                        </Label>
                        {fiscalYearsQuery.isLoading ? (
                            <p className="text-sm text-muted-foreground">
                                {tr(t, 'generate.fiscal_year_loading')}
                            </p>
                        ) : fiscalYearsQuery.isError ? (
                            <p className="text-sm text-destructive-foreground">
                                {tr(t, 'generate.fiscal_year_error')}
                            </p>
                        ) : fiscalYears.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {tr(t, 'generate.fiscal_year_empty')}
                            </p>
                        ) : (
                            <Select
                                value={fiscalYearId || undefined}
                                onValueChange={setFiscalYearId}
                                disabled={generateMutation.isPending}
                            >
                                <SelectTrigger
                                    id="itgc-audit-generate-fiscal-year"
                                    data-testid="itgc-audit-generate-fiscal-year"
                                    aria-label={tr(t, 'generate.fiscal_year')}
                                >
                                    <SelectValue
                                        placeholder={tr(
                                            t,
                                            'generate.fiscal_year_placeholder',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {fiscalYears.map((fy) => (
                                        <SelectItem
                                            key={fy.id}
                                            value={String(fy.id)}
                                        >
                                            {fy.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        {selectedFiscalYear?.start_date &&
                        selectedFiscalYear?.end_date ? (
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'generate.fiscal_year_range', {
                                    start: formatDate(
                                        selectedFiscalYear.start_date,
                                        { fallback: '—' },
                                    ),
                                    end: formatDate(
                                        selectedFiscalYear.end_date,
                                        { fallback: '—' },
                                    ),
                                })}
                            </p>
                        ) : null}
                    </div>
                    <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="itgc-audit-generate-period-start">
                                {tr(t, 'generate.period_start')}
                            </Label>
                            <Input
                                id="itgc-audit-generate-period-start"
                                data-testid="itgc-audit-generate-period-start"
                                type="date"
                                value={periodStart}
                                onChange={(event) => {
                                    setPeriodStart(event.target.value);
                                    setPeriodError(null);
                                }}
                                disabled={generateMutation.isPending}
                            />
                        </div>
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="itgc-audit-generate-period-end">
                                {tr(t, 'generate.period_end')}
                            </Label>
                            <Input
                                id="itgc-audit-generate-period-end"
                                data-testid="itgc-audit-generate-period-end"
                                type="date"
                                value={periodEnd}
                                onChange={(event) => {
                                    setPeriodEnd(event.target.value);
                                    setPeriodError(null);
                                }}
                                disabled={generateMutation.isPending}
                            />
                        </div>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {tr(t, 'generate.period_hint')}
                    </p>
                    {periodError ? (
                        <p
                            className="text-sm text-destructive-foreground"
                            role="alert"
                        >
                            {periodError}
                        </p>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={generateMutation.isPending}
                    >
                        {tr(t, 'action.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={submit}
                        disabled={
                            !fiscalYearId ||
                            fiscalYearsQuery.isLoading ||
                            generateMutation.isPending
                        }
                        data-testid="itgc-audit-generate-submit"
                    >
                        <Plus className="size-3.5" />
                        {tr(
                            t,
                            generateMutation.isPending
                                ? 'generate.submitting'
                                : 'generate.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DetailDialog({
    pkg,
    canExport,
    downloading,
    onDownload,
    onClose,
}: Readonly<{
    pkg: ItgcAuditPackage;
    canExport: boolean;
    downloading: boolean;
    onDownload: (pkg: ItgcAuditPackage) => void;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const detailQuery = useQuery<ItgcAuditPackage>({
        queryKey: ['itgc-audit-package', pkg.ulid],
        initialData: pkg,
        queryFn: async () => {
            const response = await axios.get(`${API}/${pkg.ulid}`);

            return response.data.data as ItgcAuditPackage;
        },
    });
    const detail = detailQuery.data ?? pkg;
    const findings = packageFindings(detail);
    const fiscalYearsQuery = useQuery<FiscalYearsResponse>({
        queryKey: ['itgc-audit-fiscal-years'],
        queryFn: fetchFiscalYears,
    });
    const fiscalYearLabel =
        fiscalYearsQuery.data?.data.find(
            (fiscalYear) => fiscalYear.id === detail.fiscal_year_id,
        )?.name ?? `#${detail.fiscal_year_id}`;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-testid="itgc-audit-detail-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{tr(t, 'detail.title')}</DialogTitle>
                    <DialogDescription>
                        {tr(t, 'detail.description')}
                    </DialogDescription>
                </DialogHeader>
                <div className="min-w-0 space-y-5">
                    {detailQuery.isError ? (
                        <p className="text-xs text-destructive-foreground">
                            {tr(t, 'detail.load_error')}
                        </p>
                    ) : null}
                    <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'detail.package_code')}
                            </p>
                            <p className="font-mono text-sm font-medium break-all">
                                {detail.package_code}
                            </p>
                        </div>
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'detail.period')}
                            </p>
                            <p className="text-sm tabular-nums">
                                {formatPeriod(detail)}
                            </p>
                        </div>
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'detail.status')}
                            </p>
                            <Badge
                                variant={packageStatusVariant(detail.status)}
                            >
                                {tr(
                                    t,
                                    `status.${packageStatusKey(detail.status)}`,
                                )}
                            </Badge>
                        </div>
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'detail.generated_at')}
                            </p>
                            <p className="text-sm tabular-nums">
                                {formatDateTime(detail.generated_at, {
                                    fallback: '—',
                                })}
                            </p>
                        </div>
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'detail.archive_size')}
                            </p>
                            <p
                                className="text-sm font-medium tabular-nums"
                                title={`${formatNumber(detail.archive_size_bytes, { maximumFractionDigits: 0 })} B`}
                            >
                                {formatBytes(detail.archive_size_bytes)}
                            </p>
                        </div>
                        <div className="min-w-0 space-y-0.5 rounded-xl bg-card p-3">
                            <p className="text-xs text-muted-foreground">
                                {tr(t, 'generate.fiscal_year')}
                            </p>
                            <p className="text-sm tabular-nums">
                                {fiscalYearLabel}
                            </p>
                        </div>
                    </div>
                    <div className="min-w-0 space-y-1 rounded-xl bg-card p-3">
                        <p className="text-xs text-muted-foreground">
                            {tr(t, 'detail.manifest')}
                        </p>
                        <p className="font-mono text-xs break-all">
                            {detail.manifest_sha256}
                        </p>
                    </div>
                    <section className="min-w-0 space-y-2">
                        <h3 className="text-sm font-semibold">
                            {tr(t, 'detail.controls')}
                        </h3>
                        <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                            {CONTROL_CODES.map((code) => {
                                const summary = controlSummary(detail, code);

                                return (
                                    <div
                                        key={code}
                                        className="min-w-0 space-y-1 rounded-xl bg-card p-3"
                                        data-testid={`itgc-audit-detail-control-${code}`}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-mono text-xs text-muted-foreground">
                                                    {code}
                                                </p>
                                                <p className="text-sm font-medium">
                                                    {tr(
                                                        t,
                                                        `control.${code}.name`,
                                                    )}
                                                </p>
                                            </div>
                                            <Badge
                                                variant={controlStatusVariant(
                                                    summary?.status,
                                                )}
                                            >
                                                {tr(
                                                    t,
                                                    `controls.status.${controlStatusKey(summary?.status)}`,
                                                )}
                                            </Badge>
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            {tr(
                                                t,
                                                `control.${code}.description`,
                                            )}
                                        </p>
                                        <div className="flex items-center justify-between gap-2 text-xs">
                                            <span className="text-muted-foreground">
                                                {tr(t, 'controls.findings')}
                                            </span>
                                            <span className="font-medium tabular-nums">
                                                {summary
                                                    ? formatNumber(
                                                          summary.findings_count,
                                                          {
                                                              maximumFractionDigits: 0,
                                                          },
                                                      )
                                                    : '—'}
                                            </span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                    <section
                        className="min-w-0 space-y-2"
                        data-testid="itgc-audit-sod-matrix"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 className="text-sm font-semibold">
                                {tr(t, 'detail.sod_title')}
                            </h3>
                            <Badge
                                variant={
                                    findings.sod > 0 ? 'warning' : 'success'
                                }
                            >
                                {tr(t, 'detail.sod_findings', {
                                    count: String(findings.sod),
                                })}
                            </Badge>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            {tr(t, 'detail.sod_description')}
                        </p>
                        <ul className="min-w-0 space-y-2">
                            {SOD_RULES.map((rule) => (
                                <li
                                    key={rule}
                                    className="min-w-0 space-y-0.5 rounded-xl bg-card p-3"
                                    data-testid={`itgc-audit-sod-rule-${rule}`}
                                >
                                    <p className="font-mono text-xs text-muted-foreground">
                                        {rule}
                                    </p>
                                    <p className="text-sm font-medium">
                                        {tr(t, `sod.${rule}.name`)}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {tr(t, `sod.${rule}.description`)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>
                <DialogFooter>
                    {canExport && detail.status === 'completed' ? (
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => onDownload(detail)}
                            disabled={downloading}
                        >
                            <Download className="size-3.5" />
                            {tr(
                                t,
                                downloading
                                    ? 'action.downloading'
                                    : 'action.download',
                            )}
                        </Button>
                    ) : null}
                    <Button type="button" variant="secondary" onClick={onClose}>
                        {tr(t, 'action.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function ItgcAuditPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canView = can('itgc_audit');
    const canGenerate = can('itgc_audit.generate');
    const canExport = can('itgc_audit.export');
    const canDelete = can('itgc_audit.delete');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [generateOpen, setGenerateOpen] = useState(false);
    const [detailTarget, setDetailTarget] = useState<ItgcAuditPackage | null>(
        null,
    );
    const [highlighted, setHighlighted] = useState<ItgcAuditPackage | null>(
        null,
    );
    const [deleteTarget, setDeleteTarget] = useState<ItgcAuditPackage | null>(
        null,
    );
    const [downloadingUlid, setDownloadingUlid] = useState<string | null>(null);

    const listQuery = useQuery<ItgcAuditListResponse>({
        queryKey: ['itgc-audit-packages', page, perPage],
        enabled: canView,
        queryFn: async () => {
            const response = await axios.get(API, {
                params: { page, per_page: perPage },
            });
            const payload = response.data as Partial<ItgcAuditListResponse>;

            return {
                data: Array.isArray(payload.data) ? payload.data : [],
                meta: payload.meta ?? {
                    current_page: page,
                    last_page: 1,
                    per_page: perPage,
                    total: 0,
                },
            };
        },
    });

    const rows = listQuery.data?.data ?? [];
    const meta = listQuery.data?.meta;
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
    const overviewPackage = highlighted ?? rows[0] ?? null;

    const deleteMutation = useMutation({
        mutationFn: async (pkg: ItgcAuditPackage) => {
            await axios.delete(`${API}/${pkg.ulid}`);
        },
        onSuccess: (_data, pkg) => {
            void queryClient.invalidateQueries({
                queryKey: ['itgc-audit-packages'],
            });
            queryClient.removeQueries({
                queryKey: ['itgc-audit-package', pkg.ulid],
            });
            if (highlighted?.ulid === pkg.ulid) {
                setHighlighted(null);
            }
            if (detailTarget?.ulid === pkg.ulid) {
                setDetailTarget(null);
            }
            setDeleteTarget(null);
            toast.success(tr(t, 'toast.deleted'));
        },
        onError: (error) => handleApiError(error, tr(t, 'toast.delete_failed')),
    });

    const downloadPackage = async (pkg: ItgcAuditPackage) => {
        setDownloadingUlid(pkg.ulid);
        try {
            const response = await axios.get(`${API}/${pkg.ulid}/download`, {
                responseType: 'blob',
            });
            downloadBlob(response.data as Blob, `${pkg.package_code}.zip`);
        } catch (error) {
            handleApiError(error, tr(t, 'toast.download_failed'));
        } finally {
            setDownloadingUlid(null);
        }
    };

    const openDetail = (pkg: ItgcAuditPackage) => {
        setHighlighted(pkg);
        setDetailTarget(pkg);
    };

    const baseColumns: ColumnDef<ItgcAuditPackage>[] = [
        createTextColumn<ItgcAuditPackage>({
            accessorKey: 'package_code',
            label: {
                key: 'itgc_audit.ui.table.package_code',
                fallback: 'Package Code',
            },
            primary: true,
            mobile: 'title',
            enableSorting: false,
        }),
        {
            id: 'period',
            header: () => <span>{tr(t, 'table.period')}</span>,
            cell: ({ row }) => (
                <span className="text-sm whitespace-nowrap text-muted-foreground tabular-nums">
                    {formatPeriod(row.original)}
                </span>
            ),
            meta: {
                mobile: 'subtitle',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.period',
                    fallback: 'Period',
                },
            },
        },
        {
            id: 'status',
            header: () => <span>{tr(t, 'table.status')}</span>,
            cell: ({ row }) => (
                <Badge variant={packageStatusVariant(row.original.status)}>
                    {tr(t, `status.${packageStatusKey(row.original.status)}`)}
                </Badge>
            ),
            meta: {
                mobile: 'badge',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.status',
                    fallback: 'Status',
                },
            },
        },
        {
            id: 'findings',
            header: () => (
                <div className="text-right">{tr(t, 'table.exceptions')}</div>
            ),
            cell: ({ row }) => {
                const { total, sod } = packageFindings(row.original);

                return (
                    <div
                        className="text-right tabular-nums"
                        data-testid="itgc-audit-package-findings"
                    >
                        <div className="font-medium">
                            {formatNumber(total, {
                                maximumFractionDigits: 0,
                            })}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {tr(t, 'table.sod_short', {
                                count: String(sod),
                            })}
                        </div>
                    </div>
                );
            },
            meta: {
                numeric: true,
                align: 'right',
                mobile: 'detail',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.exceptions',
                    fallback: 'Exceptions / SoD Conflicts',
                },
            },
        },
        {
            id: 'manifest_sha256',
            header: () => <span>{tr(t, 'table.manifest')}</span>,
            cell: ({ row }) => (
                <span
                    className="font-mono text-xs text-muted-foreground"
                    title={row.original.manifest_sha256}
                >
                    {shortSha(row.original.manifest_sha256)}
                </span>
            ),
            meta: {
                mobile: 'detail',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.manifest',
                    fallback: 'SHA-256 Manifest',
                },
            },
        },
        {
            id: 'archive_size_bytes',
            header: () => (
                <div className="text-right">{tr(t, 'table.size')}</div>
            ),
            cell: ({ row }) => (
                <div
                    className="text-right tabular-nums"
                    title={`${formatNumber(row.original.archive_size_bytes, { maximumFractionDigits: 0 })} B`}
                >
                    {formatBytes(row.original.archive_size_bytes)}
                </div>
            ),
            meta: {
                numeric: true,
                align: 'right',
                mobile: 'detail',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.size',
                    fallback: 'Size',
                },
            },
        },
        {
            id: 'generated_at',
            header: () => <span>{tr(t, 'table.generated_at')}</span>,
            cell: ({ row }) => (
                <span className="text-sm whitespace-nowrap text-muted-foreground tabular-nums">
                    {formatDateTime(row.original.generated_at, {
                        fallback: '—',
                    })}
                </span>
            ),
            meta: {
                mobile: 'detail',
                mobileLabel: {
                    key: 'itgc_audit.ui.table.generated_at',
                    fallback: 'Generated At',
                },
            },
        },
        { id: 'actions', enableHiding: false, size: 56 },
    ];
    const columns = baseColumns.map((column) => ({
        ...column,
        meta: { ...(column.meta ?? {}), compact: true },
    }));

    const extraActions = (pkg: ItgcAuditPackage): ReactNode[] => {
        const items: ReactNode[] = [];

        if (canExport && pkg.status === 'completed') {
            items.push(
                <DropdownMenuItem
                    key="download"
                    disabled={downloadingUlid === pkg.ulid}
                    onClick={() => void downloadPackage(pkg)}
                >
                    {tr(
                        t,
                        downloadingUlid === pkg.ulid
                            ? 'action.downloading'
                            : 'action.download',
                    )}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <>
            <Helmet>
                <title>{tr(t, 'title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    {
                        title: t('menu.itgc-audit'),
                        href: '/itgc-audit',
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={tr(t, 'title')}
                        description={tr(t, 'description')}
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => void listQuery.refetch()}
                                    disabled={!canView || listQuery.isFetching}
                                >
                                    <RefreshCw className="size-3.5" />
                                    {tr(t, 'action.refresh')}
                                </Button>
                                {canGenerate ? (
                                    <Button
                                        type="button"
                                        onClick={() => setGenerateOpen(true)}
                                        disabled={!canView}
                                        data-testid="itgc-audit-generate-button"
                                    >
                                        <Plus className="size-3.5" />
                                        {tr(t, 'generate_button')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />
                    <PageBanner tone="info" title={tr(t, 'banner.title')}>
                        {tr(t, 'banner.body')}
                    </PageBanner>
                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={tr(t, 'no_permission')}
                        />
                    ) : (
                        <>
                            <section
                                className="min-w-0 space-y-2"
                                data-testid="itgc-audit-controls-section"
                            >
                                <div className="flex flex-wrap items-baseline justify-between gap-2">
                                    <h2 className="text-base font-semibold">
                                        {tr(t, 'controls.title')}
                                    </h2>
                                    {overviewPackage ? (
                                        <p className="text-xs text-muted-foreground tabular-nums">
                                            {tr(t, 'controls.summary', {
                                                code: overviewPackage.package_code,
                                                pass: String(
                                                    overviewPackage
                                                        .controls_summary_json
                                                        ?.summary?.pass ?? 0,
                                                ),
                                                warning: String(
                                                    overviewPackage
                                                        .controls_summary_json
                                                        ?.summary?.warning ?? 0,
                                                ),
                                            })}
                                        </p>
                                    ) : null}
                                </div>
                                {overviewPackage ? (
                                    <div
                                        className="grid min-w-0 gap-3 md:grid-cols-2 xl:grid-cols-5"
                                        data-testid="itgc-audit-controls-grid"
                                    >
                                        {CONTROL_CODES.map((code) => (
                                            <ControlCard
                                                key={code}
                                                code={code}
                                                summary={controlSummary(
                                                    overviewPackage,
                                                    code,
                                                )}
                                                t={t}
                                            />
                                        ))}
                                    </div>
                                ) : (
                                    <div
                                        className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground"
                                        data-testid="itgc-audit-controls-grid"
                                    >
                                        {tr(
                                            t,
                                            listQuery.isLoading
                                                ? 'loading'
                                                : 'controls.no_package',
                                        )}
                                    </div>
                                )}
                            </section>
                            <section className="min-w-0 space-y-2">
                                <h2 className="text-base font-semibold">
                                    {tr(t, 'table.title')}
                                </h2>
                                <div
                                    className="min-w-0 rounded-xl bg-card"
                                    data-testid="itgc-audit-packages-table"
                                >
                                    <DataTable<ItgcAuditPackage>
                                        columns={columns}
                                        data={rows}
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
                                        emptyState={tr(
                                            t,
                                            listQuery.isLoading
                                                ? 'loading'
                                                : listQuery.isError
                                                  ? 'load_error'
                                                  : 'empty',
                                        )}
                                        onView={openDetail}
                                        onDelete={
                                            canDelete
                                                ? (pkg) => setDeleteTarget(pkg)
                                                : undefined
                                        }
                                        getExtraActionItems={extraActions}
                                    />
                                </div>
                            </section>
                        </>
                    )}
                </div>
            </AppLayout>
            {generateOpen ? (
                <GenerateDialog
                    onClose={() => setGenerateOpen(false)}
                    onGenerated={(pkg) => {
                        setHighlighted(pkg);
                        setPage(1);
                    }}
                />
            ) : null}
            {detailTarget ? (
                <DetailDialog
                    key={detailTarget.ulid}
                    pkg={detailTarget}
                    canExport={canExport}
                    downloading={downloadingUlid === detailTarget.ulid}
                    onDownload={(pkg) => void downloadPackage(pkg)}
                    onClose={() => setDetailTarget(null)}
                />
            ) : null}
            <DeleteConfirmationDialog<ItgcAuditPackage>
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                item={deleteTarget}
                onConfirm={() => {
                    if (deleteTarget) deleteMutation.mutate(deleteTarget);
                }}
                isLoading={deleteMutation.isPending}
                title={tr(t, 'delete.title')}
                getDeleteMessage={(pkg) =>
                    tr(t, 'delete.message', { code: pkg.package_code })
                }
            />
        </>
    );
}
