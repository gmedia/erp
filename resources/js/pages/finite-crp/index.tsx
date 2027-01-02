'use client';

import { DataTablePagination } from '@/components/common/DataTablePagination';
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
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import {
    formatDate,
    formatDateTime,
    formatNumber,
    formatPercent,
} from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarClock, MoreHorizontal, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';
import { z } from 'zod';

const API = '/api/finite-crp';
const PER_PAGE = 15;
const ALL_BRANCHES = 'all';

interface BranchOption {
    id: number;
    name: string;
}

interface WorkCenterSummary {
    work_center_id: number;
    work_center_ulid: string;
    code: string;
    name: string;
    daily_capacity_minutes: string;
    total_allocated_minutes: string;
}

interface OrderSummary {
    production_order_id: number;
    production_order_ulid: string;
    order_number: string;
    planned_start_date: string;
    planned_end_date: string;
}

interface RunSummary {
    horizon_start_date?: string;
    horizon_end_date?: string;
    dispatch_rule?: string;
    total_orders?: number;
    total_segments?: number;
    total_allocated_minutes?: string;
    work_centers?: WorkCenterSummary[];
    orders?: OrderSummary[];
}

interface ScheduleRun {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch?: { id: number; name: string } | null;
    run_number: string;
    horizon_start_date: string | null;
    horizon_end_date: string | null;
    dispatch_rule: string;
    status: string;
    summary_json: RunSummary | null;
    applied_at: string | null;
    created_by: number | null;
    applied_by: number | null;
    created_at: string | null;
    updated_at: string | null;
    operations_count?: number;
}

interface ScheduleOperation {
    id: number;
    ulid: string;
    work_center_id: number;
    work_center_ulid: string | null;
    work_center_code: string | null;
    work_center_name: string | null;
    production_order_id: number;
    production_order_ulid: string | null;
    order_number: string | null;
    bom_routing_operation_id: number;
    operation_sequence: number;
    segment_index: number;
    scheduled_date: string;
    allocated_minutes: string;
    work_center_daily_capacity_minutes: string;
    daily_utilization_pct: string;
}

interface DailyUtilization {
    work_center_id: number;
    work_center_ulid: string | null;
    work_center_code: string | null;
    work_center_name: string | null;
    scheduled_date: string;
    allocated_minutes: string;
    work_center_daily_capacity_minutes: string;
    utilization_pct: string;
}

interface ScheduleRunDetail extends ScheduleRun {
    operations: ScheduleOperation[];
    daily_utilization: DailyUtilization[];
}

interface RunsResponse {
    data: ScheduleRun[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

interface SimulatePayload {
    horizon_start_date: string;
    horizon_end_date: string;
    branch_id?: number;
}

const simulateSchema = z
    .object({
        horizon_start_date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/),
        horizon_end_date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/),
        branch_id: z.string(),
    })
    .refine((values) => values.horizon_end_date >= values.horizon_start_date, {
        path: ['horizon_end_date'],
    });

function statusVariant(status: string): BadgeVariant {
    if (status === 'applied') return 'success';
    if (status === 'simulated') return 'warning';

    return 'outline';
}

function decimalText(
    value: string | number | null | undefined,
    suffix = '',
): string {
    if (value === null || value === undefined || value === '') return '—';

    const numeric = Number(value);

    if (!Number.isFinite(numeric)) return `${value}${suffix}`;

    return `${formatNumber(numeric, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}${suffix}`;
}

function horizonText(
    run: Pick<ScheduleRun, 'horizon_start_date' | 'horizon_end_date'>,
): string {
    if (!run.horizon_start_date && !run.horizon_end_date) return '—';

    return `${formatDate(run.horizon_start_date, { fallback: '—' })} – ${formatDate(
        run.horizon_end_date,
        { fallback: '—' },
    )}`;
}

function KpiCard({
    label,
    testId,
    children,
}: Readonly<{ label: string; testId: string; children: ReactNode }>) {
    return (
        <Card className="min-w-0 gap-1 rounded-xl py-4" data-testid={testId}>
            <CardHeader className="px-4">
                <CardDescription className="text-sm">{label}</CardDescription>
            </CardHeader>
            <CardContent className="px-4">{children}</CardContent>
        </Card>
    );
}

function SimulateFiniteCrpDialog({
    branches,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    branches: BranchOption[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: SimulatePayload) => void;
}>) {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) =>
        t(`finite_crp.ui.${key}`, params);
    const [startDate, setStartDate] = useState(() =>
        toDateInputValue(new Date()),
    );
    const [endDate, setEndDate] = useState(() =>
        toDateInputValue(new Date(Date.now() + 7 * 24 * 60 * 60 * 1000)),
    );
    const [branchId, setBranchId] = useState(ALL_BRANCHES);

    const handleSubmit = () => {
        const parsed = simulateSchema.safeParse({
            horizon_start_date: startDate,
            horizon_end_date: endDate,
            branch_id: branchId,
        });

        if (!parsed.success) {
            toast.error(ui('dialog.invalid_dates'));

            return;
        }

        const payload: SimulatePayload = {
            horizon_start_date: parsed.data.horizon_start_date,
            horizon_end_date: parsed.data.horizon_end_date,
        };

        if (parsed.data.branch_id !== ALL_BRANCHES) {
            payload.branch_id = Number(parsed.data.branch_id);
        }

        onSubmit(payload);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui('detail.close')}
                className="sm:max-w-lg"
                data-testid="finite-crp-simulate-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui('dialog.simulate_title')}</DialogTitle>
                    <DialogDescription>
                        {ui('dialog.simulate_description')}
                    </DialogDescription>
                </DialogHeader>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        handleSubmit();
                    }}
                    className="space-y-3"
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="finite-crp-start-date">
                                {ui('dialog.start_date')}
                            </Label>
                            <Input
                                id="finite-crp-start-date"
                                type="date"
                                value={startDate}
                                onChange={(event) =>
                                    setStartDate(event.target.value)
                                }
                                data-testid="finite-crp-start-date"
                                required
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="finite-crp-end-date">
                                {ui('dialog.end_date')}
                            </Label>
                            <Input
                                id="finite-crp-end-date"
                                type="date"
                                value={endDate}
                                onChange={(event) =>
                                    setEndDate(event.target.value)
                                }
                                data-testid="finite-crp-end-date"
                                required
                            />
                        </div>
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="finite-crp-branch">
                            {ui('dialog.branch')}
                        </Label>
                        <Select value={branchId} onValueChange={setBranchId}>
                            <SelectTrigger
                                id="finite-crp-branch"
                                aria-label={ui('dialog.branch')}
                                data-testid="finite-crp-branch"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_BRANCHES}>
                                    {ui('dialog.branch_all')}
                                </SelectItem>
                                {branches.map((branch) => (
                                    <SelectItem
                                        key={branch.id}
                                        value={String(branch.id)}
                                    >
                                        {branch.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                            disabled={isSaving}
                        >
                            {ui('dialog.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={isSaving}
                            data-testid="finite-crp-simulate-submit"
                        >
                            {isSaving
                                ? ui('dialog.submitting')
                                : ui('dialog.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RunDetailDialog({
    ulid,
    run,
    detail,
    isLoading,
    isError,
    canApply,
    canDelete,
    isApplying,
    isDeleting,
    onClose,
    onApply,
    onDelete,
}: Readonly<{
    ulid: string;
    run: ScheduleRun | null;
    detail: ScheduleRunDetail | null;
    isLoading: boolean;
    isError: boolean;
    canApply: boolean;
    canDelete: boolean;
    isApplying: boolean;
    isDeleting: boolean;
    onClose: () => void;
    onApply: () => void;
    onDelete: () => void;
}>) {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) =>
        t(`finite_crp.ui.${key}`, params);
    const isMobile = useIsMobile();
    const data = detail ?? run;
    const summary = data?.summary_json ?? null;
    const operations = detail?.operations ?? [];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui('detail.close')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-4xl"
                data-testid="finite-crp-detail-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui('detail.title')}</DialogTitle>
                    <DialogDescription>
                        {ui('detail.description', {
                            run: data?.run_number ?? ulid,
                            horizon: data ? horizonText(data) : '—',
                        })}
                    </DialogDescription>
                </DialogHeader>
                {isLoading ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                        {ui('detail.loading')}
                    </p>
                ) : isError ? (
                    <p className="py-6 text-center text-sm text-destructive-foreground">
                        {ui('detail.load_error')}
                    </p>
                ) : (
                    <div className="min-w-0 space-y-4">
                        <div className="grid gap-3 rounded-xl bg-card p-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('column.status')}
                                </p>
                                <div>
                                    <Badge
                                        variant={statusVariant(
                                            data?.status ?? '',
                                        )}
                                    >
                                        {data?.status === 'simulated'
                                            ? ui('status.simulated')
                                            : data?.status === 'applied'
                                              ? ui('status.applied')
                                              : (data?.status ?? '—')}
                                    </Badge>
                                </div>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.branch')}
                                </p>
                                <p className="text-sm font-medium">
                                    {data?.branch?.name ??
                                        ui('detail.no_branch')}
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.dispatch_rule')}
                                </p>
                                <p className="text-sm font-medium">
                                    {data?.dispatch_rule === 'edd'
                                        ? ui('dispatch_rule.edd')
                                        : (data?.dispatch_rule ?? '—')}
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.horizon')}
                                </p>
                                <p className="text-sm font-medium tabular-nums">
                                    {data ? horizonText(data) : '—'}
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.created_at')}
                                </p>
                                <p className="text-sm font-medium tabular-nums">
                                    {formatDateTime(data?.created_at, {
                                        fallback: '—',
                                    })}
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.applied_at')}
                                </p>
                                <p className="text-sm font-medium tabular-nums">
                                    {data?.applied_at
                                        ? formatDateTime(data.applied_at, {
                                              fallback: '—',
                                          })
                                        : ui('not_set')}
                                </p>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <p className="text-xs text-muted-foreground">
                                    {ui('detail.total_allocated')}
                                </p>
                                <p className="text-sm font-medium tabular-nums">
                                    {decimalText(
                                        summary?.total_allocated_minutes,
                                    )}
                                </p>
                            </div>
                        </div>
                        <div className="min-w-0 space-y-2">
                            <h2 className="text-base font-semibold">
                                {ui('detail.daily_load')}
                            </h2>
                            {operations.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {ui('detail.no_operations')}
                                </p>
                            ) : isMobile ? (
                                <div
                                    className="min-w-0 space-y-2 md:hidden"
                                    data-testid="finite-crp-detail-table"
                                >
                                    {operations.map((operation) => (
                                        <article
                                            key={operation.ulid}
                                            className="min-w-0 rounded-xl bg-card p-3"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="font-medium tabular-nums">
                                                        {formatDate(
                                                            operation.scheduled_date,
                                                            { fallback: '—' },
                                                        )}
                                                    </p>
                                                    <p
                                                        className="truncate text-sm text-muted-foreground"
                                                        title={
                                                            operation.work_center_name ??
                                                            '—'
                                                        }
                                                    >
                                                        {operation.work_center_name ??
                                                            '—'}{' '}
                                                        ·{' '}
                                                        {operation.work_center_code ??
                                                            '—'}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground tabular-nums">
                                                        {ui(
                                                            'detail.column.production_order',
                                                        )}
                                                        :{' '}
                                                        {operation.order_number ??
                                                            '—'}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant="outline"
                                                    className="tabular-nums"
                                                >
                                                    {ui(
                                                        'detail.column.operation_sequence',
                                                    )}{' '}
                                                    {
                                                        operation.operation_sequence
                                                    }{' '}
                                                    ·{' '}
                                                    {ui(
                                                        'detail.column.segment_index',
                                                    )}{' '}
                                                    {operation.segment_index}
                                                </Badge>
                                            </div>
                                            <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                                                <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                    <p className="text-muted-foreground">
                                                        {ui(
                                                            'detail.column.allocated_minutes',
                                                        )}
                                                    </p>
                                                    <p className="text-right font-medium tabular-nums">
                                                        {decimalText(
                                                            operation.allocated_minutes,
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                    <p className="text-muted-foreground">
                                                        {ui(
                                                            'detail.column.capacity_minutes',
                                                        )}
                                                    </p>
                                                    <p className="text-right font-medium tabular-nums">
                                                        {decimalText(
                                                            operation.work_center_daily_capacity_minutes,
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="col-span-2 flex items-center justify-between gap-2 rounded-lg bg-secondary/60 p-2 text-xs">
                                                    <span className="text-muted-foreground">
                                                        {ui(
                                                            'detail.column.utilization_pct',
                                                        )}
                                                    </span>
                                                    <span className="font-medium tabular-nums">
                                                        {decimalText(
                                                            operation.daily_utilization_pct,
                                                            '%',
                                                        )}
                                                    </span>
                                                </div>
                                            </div>
                                        </article>
                                    ))}
                                </div>
                            ) : (
                                <div className="hidden min-w-0 rounded-xl bg-card p-2 md:block">
                                    <Table data-testid="finite-crp-detail-table">
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(
                                                        'detail.column.scheduled_date',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        'detail.column.work_center',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        'detail.column.production_order',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'detail.column.operation_sequence',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'detail.column.segment_index',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'detail.column.allocated_minutes',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'detail.column.capacity_minutes',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'detail.column.utilization_pct',
                                                    )}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {operations.map((operation) => (
                                                <TableRow key={operation.ulid}>
                                                    <TableCell className="tabular-nums">
                                                        {formatDate(
                                                            operation.scheduled_date,
                                                            { fallback: '—' },
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="min-w-0 space-y-0.5">
                                                            <p className="font-medium">
                                                                {operation.work_center_name ??
                                                                    '—'}
                                                            </p>
                                                            <p className="text-xs text-muted-foreground tabular-nums">
                                                                {operation.work_center_code ??
                                                                    '—'}
                                                            </p>
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="tabular-nums">
                                                        {operation.order_number ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {
                                                            operation.operation_sequence
                                                        }
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {
                                                            operation.segment_index
                                                        }
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {decimalText(
                                                            operation.allocated_minutes,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {decimalText(
                                                            operation.work_center_daily_capacity_minutes,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {decimalText(
                                                            operation.daily_utilization_pct,
                                                            '%',
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </div>
                    </div>
                )}
                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={isApplying || isDeleting}
                    >
                        {ui('detail.close')}
                    </Button>
                    {data?.status === 'simulated' && canDelete ? (
                        <Button
                            type="button"
                            variant="destructive-soft"
                            onClick={onDelete}
                            disabled={isApplying || isDeleting}
                        >
                            {isDeleting ? ui('deleting') : ui('delete')}
                        </Button>
                    ) : null}
                    {data?.status === 'simulated' && canApply ? (
                        <Button
                            type="button"
                            onClick={onApply}
                            disabled={isApplying || isDeleting}
                        >
                            {isApplying ? ui('applying') : ui('apply')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function FiniteCrpPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const isMobile = useIsMobile();
    const canView = can('finite_crp');
    const canCreate = can('finite_crp.create');
    const canApply = can('finite_crp.apply');
    const canDelete = can('finite_crp.delete');
    const ui = (key: string, params?: Record<string, string>) =>
        t(`finite_crp.ui.${key}`, params);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [simulateOpen, setSimulateOpen] = useState(false);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<ScheduleRun | null>(null);

    const runsQuery = useQuery({
        queryKey: ['finite-crp-runs', page, perPage],
        enabled: canView,
        queryFn: async () => {
            const { data } = await axios.get(API, {
                params: { page, per_page: perPage },
            });

            return data as RunsResponse;
        },
    });

    const latestQuery = useQuery({
        queryKey: ['finite-crp-latest'],
        enabled: canView,
        queryFn: async () => {
            const { data } = await axios.get(API, {
                params: { per_page: 1 },
            });

            return ((data as { data?: ScheduleRun[] }).data ?? [])[0] ?? null;
        },
    });

    const latestRun = latestQuery.data ?? null;

    const latestDetailQuery = useQuery({
        queryKey: ['finite-crp-run', latestRun?.ulid],
        enabled: canView && latestRun !== null,
        queryFn: async () => {
            if (latestRun === null) return null;

            const { data } = await axios.get(`${API}/${latestRun.ulid}`);

            return (data as { data: ScheduleRunDetail }).data;
        },
    });

    const detailQuery = useQuery({
        queryKey: ['finite-crp-run', detailUlid],
        enabled: canView && detailUlid !== null,
        queryFn: async () => {
            if (detailUlid === null) return null;

            const { data } = await axios.get(`${API}/${detailUlid}`);

            return (data as { data: ScheduleRunDetail }).data;
        },
    });

    const branchesQuery = useQuery({
        queryKey: ['finite-crp-branches'],
        enabled: canView && canCreate && simulateOpen,
        queryFn: async () => {
            const { data } = await axios.get('/api/branches', {
                params: { per_page: 100 },
            });

            return ((data as { data?: BranchOption[] }).data ??
                []) as BranchOption[];
        },
    });

    const invalidateLists = () => {
        void queryClient.invalidateQueries({ queryKey: ['finite-crp-runs'] });
        void queryClient.invalidateQueries({ queryKey: ['finite-crp-latest'] });
    };

    const invalidate = () => {
        invalidateLists();
        void queryClient.invalidateQueries({ queryKey: ['finite-crp-run'] });
    };

    const simulateMutation = useMutation({
        mutationFn: async (payload: SimulatePayload) => {
            const { data } = await axios.post(`${API}/simulate`, payload);

            return (data as { data: ScheduleRun }).data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(ui('toast.simulated'));
            setSimulateOpen(false);
            setPage(1);
        },
        onError: (error) => handleApiError(error, ui('toast.simulate_failed')),
    });

    const applyMutation = useMutation({
        mutationFn: async (ulid: string) => {
            const { data } = await axios.post(`${API}/${ulid}/apply`);

            return (data as { data: ScheduleRun }).data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(ui('toast.applied'));
        },
        onError: (error) => handleApiError(error, ui('toast.apply_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${API}/${ulid}`);
        },
        onSuccess: (_data, ulid) => {
            invalidateLists();
            queryClient.removeQueries({
                queryKey: ['finite-crp-run', ulid],
            });
            toast.success(ui('toast.deleted'));
            setDeleteTarget(null);
            setDetailUlid(null);
        },
        onError: (error) => handleApiError(error, ui('toast.delete_failed')),
    });

    const rows = runsQuery.data?.data ?? [];
    const meta = runsQuery.data?.meta;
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
    const totalRuns = meta?.total ?? rows.length;
    const latestStatus = latestRun?.status ?? null;
    const latestStatusLabel =
        latestStatus === 'simulated'
            ? ui('status.simulated')
            : latestStatus === 'applied'
              ? ui('status.applied')
              : ui('status.none');
    const latestDetail = latestDetailQuery.data ?? null;
    const workCentersScheduled =
        latestDetail?.summary_json?.work_centers?.length ??
        latestRun?.summary_json?.work_centers?.length ??
        0;
    const dailyUtilization = latestDetail?.daily_utilization ?? [];
    const maxUtilization = dailyUtilization.reduce((max, item) => {
        const numeric = Number(item.utilization_pct);

        return Number.isFinite(numeric) && numeric > max ? numeric : max;
    }, 0);
    const maxUtilizationText =
        dailyUtilization.length > 0
            ? formatPercent(Math.min(100, maxUtilization), {
                  minimumFractionDigits: 2,
                  maximumFractionDigits: 2,
              })
            : ui('not_set');
    const selectedRun = detailUlid
        ? (rows.find((run) => run.ulid === detailUlid) ?? null)
        : null;

    const handleOpenDelete = () => {
        const target = detailQuery.data ?? selectedRun;

        if (target) {
            setDeleteTarget(target);
        }
    };

    const runStatusLabel = (status: string) =>
        status === 'simulated'
            ? ui('status.simulated')
            : status === 'applied'
              ? ui('status.applied')
              : status;

    const renderRunActions = (run: ScheduleRun) => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-8 text-muted-foreground hover:text-foreground max-md:size-11"
                    aria-label={ui('column.actions')}
                    data-testid="finite-crp-view-button"
                >
                    <MoreHorizontal className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onClick={() => setDetailUlid(run.ulid)}>
                    {ui('view')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <>
            <Helmet>
                <title>{ui('title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.finite_crp'), href: '/finite-crp' },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={ui('title')}
                        description={ui('description')}
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    variant="secondary"
                                    onClick={() => {
                                        void runsQuery.refetch();
                                    }}
                                    disabled={!canView || runsQuery.isFetching}
                                >
                                    <RefreshCw className="size-3.5" />
                                    {ui('refresh')}
                                </Button>
                                {canCreate ? (
                                    <Button
                                        onClick={() => setSimulateOpen(true)}
                                        data-testid="finite-crp-simulate-button"
                                    >
                                        <CalendarClock className="size-3.5" />
                                        {ui('simulate')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />
                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={ui('no_permission')}
                        />
                    ) : (
                        <>
                            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                                <KpiCard
                                    label={ui('kpi.total_runs')}
                                    testId="finite-crp-kpi-total-runs"
                                >
                                    <p
                                        className="text-3xl font-semibold tabular-nums"
                                        data-testid="finite-crp-kpi-total-runs-value"
                                    >
                                        {totalRuns}
                                    </p>
                                </KpiCard>
                                <KpiCard
                                    label={ui('kpi.latest_status')}
                                    testId="finite-crp-kpi-latest-status"
                                >
                                    <div className="flex h-9 items-center">
                                        <Badge
                                            variant={statusVariant(
                                                latestStatus ?? '',
                                            )}
                                            className="text-sm"
                                            data-testid="finite-crp-kpi-latest-status-value"
                                        >
                                            {latestStatusLabel}
                                        </Badge>
                                    </div>
                                </KpiCard>
                                <KpiCard
                                    label={ui('kpi.work_centers')}
                                    testId="finite-crp-kpi-work-centers"
                                >
                                    <p
                                        className="text-3xl font-semibold tabular-nums"
                                        data-testid="finite-crp-kpi-work-centers-value"
                                    >
                                        {workCentersScheduled}
                                    </p>
                                </KpiCard>
                                <KpiCard
                                    label={ui('kpi.max_utilization')}
                                    testId="finite-crp-kpi-max-utilization"
                                >
                                    <p
                                        className="text-3xl font-semibold tabular-nums"
                                        data-testid="finite-crp-kpi-max-utilization-value"
                                    >
                                        {maxUtilizationText}
                                    </p>
                                </KpiCard>
                            </div>
                            {isMobile ? (
                                <div
                                    className="min-w-0 space-y-2 md:hidden"
                                    data-testid="finite-crp-runs-table"
                                >
                                    <div className="sr-only">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th scope="col">
                                                        {ui(
                                                            'column.run_number',
                                                        )}
                                                    </th>
                                                    <th scope="col">
                                                        {ui('column.horizon')}
                                                    </th>
                                                    <th scope="col">
                                                        {ui('column.status')}
                                                    </th>
                                                    <th scope="col">
                                                        {ui('column.orders')}
                                                    </th>
                                                    <th scope="col">
                                                        {ui('column.segments')}
                                                    </th>
                                                    <th scope="col">
                                                        {ui(
                                                            'column.allocated_minutes',
                                                        )}
                                                    </th>
                                                    <th scope="col">
                                                        {ui(
                                                            'column.created_at',
                                                        )}
                                                    </th>
                                                    <th scope="col">
                                                        {ui('column.actions')}
                                                    </th>
                                                </tr>
                                            </thead>
                                        </table>
                                    </div>
                                    {runsQuery.isLoading ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {ui('loading')}
                                        </div>
                                    ) : runsQuery.isError ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-destructive-foreground">
                                            {ui('load_error')}
                                        </div>
                                    ) : rows.length === 0 ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {ui('empty')}
                                        </div>
                                    ) : (
                                        rows.map((run) => {
                                            const summary =
                                                run.summary_json ?? null;
                                            const segments =
                                                run.operations_count ??
                                                summary?.total_segments ??
                                                0;

                                            return (
                                                <article
                                                    key={run.ulid}
                                                    data-testid="finite-crp-run-row"
                                                    className="min-w-0 rounded-xl bg-card p-3"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="min-w-0 space-y-0.5">
                                                            <p className="font-medium tabular-nums">
                                                                {run.run_number}
                                                            </p>
                                                            <p className="truncate text-xs text-muted-foreground">
                                                                {run.branch
                                                                    ?.name ??
                                                                    ui(
                                                                        'detail.no_branch',
                                                                    )}
                                                            </p>
                                                        </div>
                                                        <Badge
                                                            variant={statusVariant(
                                                                run.status,
                                                            )}
                                                        >
                                                            {runStatusLabel(
                                                                run.status,
                                                            )}
                                                        </Badge>
                                                    </div>
                                                    <div className="mt-2 flex flex-wrap items-baseline gap-1.5 text-xs">
                                                        <span className="text-muted-foreground">
                                                            {ui(
                                                                'column.horizon',
                                                            )}
                                                        </span>
                                                        <span className="font-medium tabular-nums">
                                                            {horizonText(run)}
                                                        </span>
                                                    </div>
                                                    <div className="mt-2 grid grid-cols-3 gap-2 text-xs">
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    'column.orders',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {summary?.total_orders ??
                                                                    0}
                                                            </p>
                                                        </div>
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    'column.segments',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {segments}
                                                            </p>
                                                        </div>
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    'column.allocated_minutes',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {decimalText(
                                                                    summary?.total_allocated_minutes,
                                                                )}
                                                            </p>
                                                        </div>
                                                    </div>
                                                    <div className="mt-2 flex items-center justify-between gap-2">
                                                        <p className="text-xs text-muted-foreground tabular-nums">
                                                            {formatDateTime(
                                                                run.created_at,
                                                                {
                                                                    fallback:
                                                                        '—',
                                                                },
                                                            )}
                                                        </p>
                                                        {renderRunActions(run)}
                                                    </div>
                                                </article>
                                            );
                                        })
                                    )}
                                </div>
                            ) : (
                                <div
                                    className="hidden min-w-0 rounded-xl bg-card p-2 md:block"
                                    data-testid="finite-crp-runs-table"
                                >
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui('column.run_number')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui('column.horizon')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui('column.status')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui('column.orders')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui('column.segments')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        'column.allocated_minutes',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui('column.created_at')}
                                                </TableHead>
                                                <TableHead className="sticky right-0 bg-card text-right">
                                                    {ui('column.actions')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {runsQuery.isLoading ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={8}
                                                        className="h-24 text-center text-muted-foreground"
                                                    >
                                                        {ui('loading')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : runsQuery.isError ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={8}
                                                        className="h-24 text-center text-destructive-foreground"
                                                    >
                                                        {ui('load_error')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : rows.length === 0 ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={8}
                                                        className="h-24 text-center text-muted-foreground"
                                                    >
                                                        {ui('empty')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                rows.map((run) => {
                                                    const summary =
                                                        run.summary_json ??
                                                        null;
                                                    const segments =
                                                        run.operations_count ??
                                                        summary?.total_segments ??
                                                        0;

                                                    return (
                                                        <TableRow
                                                            key={run.ulid}
                                                            data-testid="finite-crp-run-row"
                                                        >
                                                            <TableCell>
                                                                <div className="min-w-0 space-y-0.5">
                                                                    <p className="font-medium tabular-nums">
                                                                        {
                                                                            run.run_number
                                                                        }
                                                                    </p>
                                                                    <p className="text-xs text-muted-foreground">
                                                                        {run
                                                                            .branch
                                                                            ?.name ??
                                                                            ui(
                                                                                'detail.no_branch',
                                                                            )}
                                                                    </p>
                                                                </div>
                                                            </TableCell>
                                                            <TableCell className="tabular-nums">
                                                                {horizonText(
                                                                    run,
                                                                )}
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge
                                                                    variant={statusVariant(
                                                                        run.status,
                                                                    )}
                                                                >
                                                                    {runStatusLabel(
                                                                        run.status,
                                                                    )}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="text-right tabular-nums">
                                                                {summary?.total_orders ??
                                                                    0}
                                                            </TableCell>
                                                            <TableCell className="text-right tabular-nums">
                                                                {segments}
                                                            </TableCell>
                                                            <TableCell className="text-right tabular-nums">
                                                                {decimalText(
                                                                    summary?.total_allocated_minutes,
                                                                )}
                                                            </TableCell>
                                                            <TableCell className="text-muted-foreground tabular-nums">
                                                                {formatDateTime(
                                                                    run.created_at,
                                                                    {
                                                                        fallback:
                                                                            '—',
                                                                    },
                                                                )}
                                                            </TableCell>
                                                            <TableCell className="sticky right-0 bg-card text-right">
                                                                {renderRunActions(
                                                                    run,
                                                                )}
                                                            </TableCell>
                                                        </TableRow>
                                                    );
                                                })
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                            {rows.length > 0 ? (
                                <DataTablePagination
                                    pagination={pagination}
                                    onPageChange={setPage}
                                    onPageSizeChange={(size) => {
                                        setPerPage(size);
                                        setPage(1);
                                    }}
                                    disabled={runsQuery.isFetching}
                                />
                            ) : null}
                        </>
                    )}
                </div>
            </AppLayout>
            {simulateOpen ? (
                <SimulateFiniteCrpDialog
                    branches={branchesQuery.data ?? []}
                    isSaving={simulateMutation.isPending}
                    onClose={() => setSimulateOpen(false)}
                    onSubmit={(payload) => simulateMutation.mutate(payload)}
                />
            ) : null}
            {detailUlid ? (
                <RunDetailDialog
                    ulid={detailUlid}
                    run={selectedRun}
                    detail={detailQuery.data ?? null}
                    isLoading={detailQuery.isLoading}
                    isError={detailQuery.isError}
                    canApply={canApply}
                    canDelete={canDelete}
                    isApplying={applyMutation.isPending}
                    isDeleting={deleteMutation.isPending}
                    onClose={() => setDetailUlid(null)}
                    onApply={() => applyMutation.mutate(detailUlid)}
                    onDelete={handleOpenDelete}
                />
            ) : null}
            <DeleteConfirmationDialog<ScheduleRun>
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                item={deleteTarget}
                onConfirm={() => {
                    if (deleteTarget) {
                        deleteMutation.mutate(deleteTarget.ulid);
                    }
                }}
                isLoading={deleteMutation.isPending}
                title={ui('delete_title')}
                getDeleteMessage={(run) =>
                    ui('delete_message', { run: run.run_number })
                }
            />
        </>
    );
}
