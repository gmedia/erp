'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, RefreshCw, ScanBarcode } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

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
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { parseGs1Barcode, type Gs1ParseResult } from '@/components/wms/gs1-128';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { handleApiError } from '@/utils/errorHandling';
import { formatDate, formatDateTime, formatNumber } from '@/utils/formatters';

const API = '/api/mes';
const PENDING_EVENT_KEY = 'mes.pending-event';
const ALL_WORK_CENTERS = 'all';

/**
 * Tombol aksi stasiun: 56px di tablet, ponsel, dan panel sentuh selebar apa pun;
 * diringkas hanya di layar lebar yang sama sekali tidak punya masukan sentuh.
 */
const TOUCH_ACTION_CLASS = 'min-h-14 xl:not-any-pointer-coarse:min-h-10';
const TOUCH_ROW_ACTION_CLASS = 'min-h-14 xl:not-any-pointer-coarse:min-h-8';

type QueueStatus = 'all' | 'released' | 'in_progress';
type Translate = (key: string, params?: Record<string, string>) => string;

interface MesProduct {
    id: number;
    code: string;
    name: string;
}

interface MesOrder {
    id: number;
    ulid: string;
    order_number: string;
    status: string;
    product_id: number;
    quantity: string;
    quantity_completed: string;
    quantity_scrapped: string;
    unit_id: number;
    branch_id: number | null;
    company_id: number | null;
    actual_start_date: string | null;
    actual_end_date: string | null;
    overhead_cost: string;
    total_cost: string;
    product: MesProduct | null;
}

interface MesWorkCenter {
    id: number;
    ulid: string;
    code: string;
    name: string;
    branch_id: number | null;
    company_id: number;
    setup_rate_per_hour: string;
    run_rate_per_hour: string;
    overhead_rate_per_hour: string;
    is_active: boolean;
}

interface MesOperationLog {
    id: number;
    ulid: string;
    company_id: number;
    mes_work_session_id: number | null;
    production_order_id: number;
    bom_routing_operation_id: number | null;
    work_center_id: number;
    operator_employee_id: number | null;
    client_event_uuid: string;
    event_type: string;
    payload_hash: string;
    good_qty: string;
    scrap_qty: string;
    scrap_reason_code: string | null;
    scanned_gs1_raw: string | null;
    resolved_product_lot_id: number | null;
    occurred_at: string | null;
    created_by: number | null;
}

interface MesSession {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    production_order_id: number;
    bom_routing_operation_id: number | null;
    work_center_id: number;
    operator_employee_id: number | null;
    status: string;
    started_at: string | null;
    paused_at: string | null;
    ended_at: string | null;
    accumulated_active_seconds: number;
    reported_good_qty: string;
    reported_scrap_qty: string;
    work_center: MesWorkCenter | null;
    production_order: MesOrder | null;
    logs: MesOperationLog[] | null;
}

interface MesIndexResponse {
    data: {
        orders: MesOrder[];
        sessions: MesSession[];
        work_centers: MesWorkCenter[];
    };
}

interface MesEventResponse {
    data: {
        replayed: boolean;
        log: MesOperationLog;
        session: MesSession | null;
        production_order: MesOrder | null;
    };
    replayed: boolean;
}

interface MesEventPayload {
    client_event_uuid: string;
    production_order_id: number;
    work_center_id: number;
    event_type: string;
    good_qty?: string;
    scrap_qty?: string;
    scrap_reason_code?: string;
    scanned_gs1_raw?: string;
}

interface MesCompleteOrderPayload {
    client_event_uuid: string;
    work_center_id?: number;
    good_qty?: string;
    scrap_qty?: string;
    scrap_reason_code?: string;
}

interface MesSubmitInput {
    kind: 'event' | 'complete';
    orderUlid?: string;
    payload: MesEventPayload | MesCompleteOrderPayload;
    eventType: string;
    successKey: string;
    successParams?: Record<string, string>;
}

const STATUS_LABEL_KEYS: Record<string, string> = {
    released: 'mes.ui.status_released',
    in_progress: 'mes.ui.status_in_progress',
    active: 'mes.ui.status_active',
    paused: 'mes.ui.status_paused',
    completed: 'mes.ui.status_completed',
};

const EVENT_LABEL_KEYS: Record<string, string> = {
    start: 'mes.ui.event_start',
    pause: 'mes.ui.event_pause',
    resume: 'mes.ui.event_resume',
    record_output: 'mes.ui.event_record_output',
    record_scrap: 'mes.ui.event_record_scrap',
    scan_material: 'mes.ui.event_scan_material',
    complete_order: 'mes.ui.event_complete_order',
};

const EVENT_BADGE_VARIANTS: Record<string, BadgeVariant> = {
    start: 'info',
    pause: 'warning',
    resume: 'info',
    record_output: 'success',
    record_scrap: 'destructive-soft',
    scan_material: 'neutral',
    complete_order: 'success',
};

function newClientEventUuid(): string {
    return crypto.randomUUID();
}

function statusLabelKey(status: string): string {
    return STATUS_LABEL_KEYS[status] ?? status;
}

function orderStatusVariant(status: string): BadgeVariant {
    if (status === 'completed') return 'success';
    if (status === 'in_progress') return 'info';
    if (status === 'released') return 'warning';

    return 'outline';
}

function sessionStatusVariant(status: string): BadgeVariant {
    if (status === 'active' || status === 'completed') return 'success';
    if (status === 'paused') return 'warning';

    return 'outline';
}

function eventTypeLabel(t: Translate, eventType: string): string {
    const key = EVENT_LABEL_KEYS[eventType];

    return key ? t(key) : eventType;
}

function formatQuantity(value: string | number | null | undefined): string {
    const numeric = Number(value ?? 0);

    if (!Number.isFinite(numeric)) {
        return '0';
    }

    return formatNumber(Number(numeric.toFixed(4)), {
        maximumFractionDigits: 4,
    });
}

function formatDateOnly(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

    if (!match) {
        return formatDate(value, { fallback: '—' });
    }

    return formatDate(
        new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])),
        { fallback: '—' },
    );
}

function formatMinutes(seconds: number): number {
    return Math.max(0, Math.floor(seconds / 60));
}

function isPositiveQuantity(value: string): boolean {
    return /^\d+(?:\.\d+)?$/.test(value) && Number(value) > 0;
}

function mergeLogs(
    current: MesOperationLog[],
    incoming: MesOperationLog[],
): MesOperationLog[] {
    const byUlid = new Map<string, MesOperationLog>();

    for (const log of [...current, ...incoming]) {
        byUlid.set(log.ulid, log);
    }

    return [...byUlid.values()].sort((a, b) => {
        const timeA = a.occurred_at ? Date.parse(a.occurred_at) : 0;
        const timeB = b.occurred_at ? Date.parse(b.occurred_at) : 0;

        if (timeA !== timeB) return timeB - timeA;

        return b.id - a.id;
    });
}

function isRetryableError(error: unknown): boolean {
    const status = (error as { response?: { status?: number } } | null)
        ?.response?.status;

    return (
        status === undefined || status === 0 || status === 429 || status >= 500
    );
}

function readPendingEvent(): MesSubmitInput | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        const raw = window.localStorage.getItem(PENDING_EVENT_KEY);

        if (!raw) {
            return null;
        }

        const parsed: unknown = JSON.parse(raw);

        if (parsed === null || typeof parsed !== 'object') {
            return null;
        }

        const candidate = parsed as Partial<MesSubmitInput>;

        if (
            (candidate.kind !== 'event' && candidate.kind !== 'complete') ||
            candidate.payload === null ||
            typeof candidate.payload !== 'object' ||
            typeof candidate.eventType !== 'string' ||
            typeof candidate.successKey !== 'string'
        ) {
            return null;
        }

        return candidate as MesSubmitInput;
    } catch {
        return null;
    }
}

function writePendingEvent(input: MesSubmitInput): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(PENDING_EVENT_KEY, JSON.stringify(input));
    } catch {
        // Storage can be unavailable in private browsing; retry state stays in memory.
    }
}

function clearPendingEvent(): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.removeItem(PENDING_EVENT_KEY);
    } catch {
        // Ignore storage failures when clearing a pending event.
    }
}

function KpiCard({
    label,
    value,
    testId,
}: Readonly<{ label: string; value: string; testId: string }>) {
    return (
        <Card
            className="min-w-0 gap-1 py-3 max-md:border max-md:border-border"
            data-testid={testId}
        >
            <CardContent className="px-4 max-md:px-3 md:flex md:items-center md:justify-between md:gap-3">
                <p className="min-w-0 text-sm text-muted-foreground">{label}</p>
                <p
                    className="text-2xl font-semibold tabular-nums max-md:mt-0.5 max-md:text-xl"
                    data-testid={`${testId}-value`}
                >
                    {value}
                </p>
            </CardContent>
        </Card>
    );
}

function Gs1Field({
    label,
    value,
    testId,
    numeric = false,
}: Readonly<{
    label: string;
    value: string;
    testId: string;
    numeric?: boolean;
}>) {
    return (
        <div className="min-w-0 space-y-0.5">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p
                className={cn(
                    'text-sm font-medium break-all',
                    numeric && 'tabular-nums',
                )}
                data-testid={testId}
            >
                {value}
            </p>
        </div>
    );
}

function StatBlock({
    label,
    value,
    numeric = false,
}: Readonly<{ label: string; value: string; numeric?: boolean }>) {
    return (
        <div className="min-w-0 space-y-0.5">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p
                className={cn(
                    'text-sm font-medium break-words',
                    numeric && 'tabular-nums',
                )}
            >
                {value}
            </p>
        </div>
    );
}

export default function ShopFloorMesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const [workCenterFilter, setWorkCenterFilter] =
        useState<string>(ALL_WORK_CENTERS);
    const [queueStatus, setQueueStatus] = useState<QueueStatus>('all');
    const [selectedOrderUlid, setSelectedOrderUlid] = useState<string | null>(
        null,
    );
    const [selectedSessionUlid, setSelectedSessionUlid] = useState<
        string | null
    >(null);
    const [sessionSnapshot, setSessionSnapshot] = useState<MesSession | null>(
        null,
    );
    const [recentLogs, setRecentLogs] = useState<MesOperationLog[]>([]);
    const [scanValue, setScanValue] = useState('');
    const [goodDialogOpen, setGoodDialogOpen] = useState(false);
    const [goodQtyInput, setGoodQtyInput] = useState('');
    const [scrapDialogOpen, setScrapDialogOpen] = useState(false);
    const [scrapQtyInput, setScrapQtyInput] = useState('');
    const [scrapReasonInput, setScrapReasonInput] = useState('');
    const [completeOperationOpen, setCompleteOperationOpen] = useState(false);
    const [finalizeOrder, setFinalizeOrder] = useState<MesOrder | null>(null);
    const [pendingEvent, setPendingEvent] = useState<MesSubmitInput | null>(
        () => readPendingEvent(),
    );

    const indexQuery = useQuery<MesIndexResponse>({
        queryKey: ['mes', 'index'],
        queryFn: async () => {
            const response = await axios.get<MesIndexResponse>(API);

            return response.data;
        },
    });

    const orders = useMemo(
        () => indexQuery.data?.data.orders ?? [],
        [indexQuery.data],
    );
    const sessions = useMemo(
        () => indexQuery.data?.data.sessions ?? [],
        [indexQuery.data],
    );
    const workCenters = useMemo(
        () => indexQuery.data?.data.work_centers ?? [],
        [indexQuery.data],
    );

    const workCenterFilterId = useMemo(() => {
        if (workCenterFilter === ALL_WORK_CENTERS) {
            return null;
        }

        const parsed = Number.parseInt(workCenterFilter, 10);

        return Number.isFinite(parsed) ? parsed : null;
    }, [workCenterFilter]);

    const queueOrders = useMemo(() => {
        return orders.filter((order) => {
            if (queueStatus !== 'all' && order.status !== queueStatus) {
                return false;
            }

            if (workCenterFilterId === null) {
                return true;
            }

            const orderSessions = sessions.filter(
                (session) => session.production_order_id === order.id,
            );

            if (orderSessions.length === 0) {
                return true;
            }

            return orderSessions.some(
                (session) => session.work_center_id === workCenterFilterId,
            );
        });
    }, [orders, sessions, queueStatus, workCenterFilterId]);

    const effectiveOrder = useMemo(() => {
        if (selectedOrderUlid !== null) {
            const found = queueOrders.find(
                (order) => order.ulid === selectedOrderUlid,
            );

            if (found) {
                return found;
            }
        }

        return queueOrders[0] ?? null;
    }, [queueOrders, selectedOrderUlid]);

    const openSessionsForOrder = useMemo(() => {
        if (!effectiveOrder) {
            return [];
        }

        return sessions.filter(
            (session) => session.production_order_id === effectiveOrder.id,
        );
    }, [sessions, effectiveOrder]);

    const stationSession = useMemo(() => {
        if (selectedSessionUlid !== null) {
            const fromList = sessions.find(
                (session) => session.ulid === selectedSessionUlid,
            );

            if (fromList) {
                return fromList;
            }

            if (sessionSnapshot?.ulid === selectedSessionUlid) {
                return sessionSnapshot;
            }

            return null;
        }

        if (workCenterFilterId !== null) {
            return (
                openSessionsForOrder.find(
                    (session) => session.work_center_id === workCenterFilterId,
                ) ??
                openSessionsForOrder[0] ??
                null
            );
        }

        return openSessionsForOrder[0] ?? null;
    }, [
        selectedSessionUlid,
        sessions,
        sessionSnapshot,
        workCenterFilterId,
        openSessionsForOrder,
    ]);

    const stationOrder = useMemo(() => {
        const order =
            stationSession?.production_order ?? effectiveOrder ?? null;

        if (!order || order.product) {
            return order;
        }

        const product = orders.find((item) => item.id === order.id)?.product;

        return product ? { ...order, product } : order;
    }, [stationSession, effectiveOrder, orders]);

    const stationWorkCenter = useMemo(() => {
        if (stationSession?.work_center) {
            return stationSession.work_center;
        }

        const centerId = stationSession?.work_center_id ?? workCenterFilterId;

        if (centerId === null) {
            return null;
        }

        return workCenters.find((center) => center.id === centerId) ?? null;
    }, [stationSession, workCenterFilterId, workCenters]);

    const eventWorkCenterId =
        stationSession?.work_center_id ??
        workCenterFilterId ??
        workCenters[0]?.id ??
        null;
    const eventOrderId =
        stationSession?.production_order_id ?? stationOrder?.id ?? null;
    const activeSessionUlid = stationSession?.ulid ?? null;

    const sessionDetailQuery = useQuery<{ data: MesSession } | null>({
        queryKey: ['mes', 'session', activeSessionUlid],
        queryFn: async () => {
            if (!activeSessionUlid) {
                return null;
            }

            const response = await axios.get<{ data: MesSession }>(
                `${API}/sessions/${activeSessionUlid}`,
            );

            return response.data;
        },
        enabled: activeSessionUlid !== null,
    });

    useEffect(() => {
        const logs = sessionDetailQuery.data?.data.logs;

        if (logs && logs.length > 0) {
            setRecentLogs((current) => mergeLogs(current, logs));
        }
    }, [sessionDetailQuery.data]);

    const parsedScan = useMemo<Gs1ParseResult | null>(() => {
        const trimmed = scanValue.trim();

        return trimmed === '' ? null : parseGs1Barcode(trimmed);
    }, [scanValue]);

    const scannedRaw = scanValue.trim();
    const canOperate = can('mes.operate');
    const canComplete = can('mes.complete');
    const canFinishOperation =
        stationSession?.status === 'active' ||
        stationSession?.status === 'paused';
    const canFinalizeOrder = stationOrder?.status === 'in_progress';

    const totalGood = useMemo(
        () =>
            sessions.reduce(
                (sum, session) => sum + Number(session.reported_good_qty ?? 0),
                0,
            ),
        [sessions],
    );
    const totalScrap = useMemo(
        () =>
            sessions.reduce(
                (sum, session) => sum + Number(session.reported_scrap_qty ?? 0),
                0,
            ),
        [sessions],
    );

    const operationMutation = useMutation({
        mutationFn: async (input: MesSubmitInput) => {
            if (input.kind === 'complete') {
                if (!input.orderUlid) {
                    throw new Error('Missing order ULID');
                }

                const response = await axios.post<MesEventResponse>(
                    `${API}/orders/${input.orderUlid}/complete`,
                    input.payload,
                );

                return response.data;
            }

            const response = await axios.post<MesEventResponse>(
                `${API}/events`,
                input.payload,
            );

            return response.data;
        },
        onSuccess: (result, input) => {
            const replayed = result.replayed ?? result.data.replayed;

            toast.success(
                replayed
                    ? t('mes.ui.toast.replayed')
                    : t(input.successKey, input.successParams),
            );

            if (
                pendingEvent?.payload.client_event_uuid ===
                input.payload.client_event_uuid
            ) {
                setPendingEvent(null);
                clearPendingEvent();
            }

            if (result.data.log) {
                setRecentLogs((current) =>
                    mergeLogs(current, [result.data.log]),
                );
            }

            const returnedSession = result.data.session;
            const isCompletion =
                input.kind === 'complete' ||
                input.eventType === 'complete_order';

            if (isCompletion) {
                const completedOrderId =
                    result.data.production_order?.id ??
                    (input.kind === 'complete'
                        ? orders.find((order) => order.ulid === input.orderUlid)
                              ?.id
                        : undefined);
                const completedSessionId = returnedSession?.id;

                queryClient.setQueryData<MesIndexResponse>(
                    ['mes', 'index'],
                    (current) => {
                        if (!current) {
                            return current;
                        }

                        return {
                            data: {
                                ...current.data,
                                orders:
                                    completedOrderId !== undefined
                                        ? current.data.orders.filter(
                                              (order) =>
                                                  order.id !== completedOrderId,
                                          )
                                        : current.data.orders,
                                sessions: current.data.sessions.filter(
                                    (session) =>
                                        session.id !== completedSessionId &&
                                        (completedOrderId === undefined ||
                                            session.production_order_id !==
                                                completedOrderId),
                                ),
                            },
                        };
                    },
                );
                setSelectedSessionUlid(null);
                setSessionSnapshot(null);
                setSelectedOrderUlid(null);
            } else if (returnedSession) {
                const merged: MesSession = {
                    ...returnedSession,
                    work_center:
                        returnedSession.work_center ??
                        stationWorkCenter ??
                        workCenters.find(
                            (center) =>
                                center.id === returnedSession.work_center_id,
                        ) ??
                        null,
                    production_order:
                        returnedSession.production_order ??
                        stationOrder ??
                        result.data.production_order ??
                        null,
                };

                setSessionSnapshot(merged);
                setSelectedSessionUlid(merged.ulid);

                if (!selectedOrderUlid && effectiveOrder) {
                    setSelectedOrderUlid(effectiveOrder.ulid);
                }
            }

            setGoodDialogOpen(false);
            setScrapDialogOpen(false);
            setCompleteOperationOpen(false);
            setFinalizeOrder(null);
            setGoodQtyInput('');
            setScrapQtyInput('');
            setScrapReasonInput('');
            void queryClient.invalidateQueries({ queryKey: ['mes'] });
        },
        onError: (error, input) => {
            handleApiError(error, t('mes.ui.toast.event_failed'));

            if (isRetryableError(error)) {
                const pending: MesSubmitInput = {
                    kind: input.kind,
                    orderUlid: input.orderUlid,
                    payload: input.payload,
                    eventType: input.eventType,
                    successKey: input.successKey,
                    successParams: input.successParams,
                };

                setPendingEvent(pending);
                writePendingEvent(pending);
            } else if (
                pendingEvent?.payload.client_event_uuid ===
                input.payload.client_event_uuid
            ) {
                setPendingEvent(null);
                clearPendingEvent();
            }
        },
    });

    const isMutating = operationMutation.isPending;
    const canCompleteOrder =
        canComplete && stationOrder?.status === 'in_progress';

    const submitEvent = (
        eventType: string,
        payload: Omit<
            MesEventPayload,
            | 'client_event_uuid'
            | 'production_order_id'
            | 'work_center_id'
            | 'event_type'
        >,
        successKey: string,
        successParams?: Record<string, string>,
    ) => {
        if (eventOrderId === null || eventWorkCenterId === null) {
            return;
        }

        const fullPayload: MesEventPayload = {
            client_event_uuid: newClientEventUuid(),
            production_order_id: eventOrderId,
            work_center_id: eventWorkCenterId,
            event_type: eventType,
            ...payload,
        };

        operationMutation.mutate({
            kind: 'event',
            payload: fullPayload,
            eventType,
            successKey,
            successParams,
        });
    };

    const handleStart = () => {
        if (!effectiveOrder || !canOperate) {
            return;
        }

        submitEvent('start', {}, 'mes.ui.toast.start_success');
    };

    const handlePause = () => {
        if (
            !stationSession ||
            stationSession.status !== 'active' ||
            !canOperate
        ) {
            return;
        }

        submitEvent('pause', {}, 'mes.ui.toast.pause_success');
    };

    const handleResume = () => {
        if (
            !stationSession ||
            stationSession.status !== 'paused' ||
            !canOperate
        ) {
            return;
        }

        submitEvent('resume', {}, 'mes.ui.toast.resume_success');
    };

    const openGoodDialog = () => {
        setGoodQtyInput(
            parsedScan?.valid && parsedScan.quantity !== null
                ? String(parsedScan.quantity)
                : '',
        );
        setGoodDialogOpen(true);
    };

    const handleRecordOutput = () => {
        if (!canOperate) {
            return;
        }

        const qty = goodQtyInput.trim();

        if (!isPositiveQuantity(qty)) {
            toast.error(t('mes.ui.invalid_quantity'));

            return;
        }

        submitEvent(
            'record_output',
            {
                good_qty: qty,
                ...(scannedRaw !== '' ? { scanned_gs1_raw: scannedRaw } : {}),
            },
            'mes.ui.toast.output_success',
        );
    };

    const handleRecordScrap = () => {
        if (!canOperate) {
            return;
        }

        const qty = scrapQtyInput.trim();

        if (!isPositiveQuantity(qty)) {
            toast.error(t('mes.ui.invalid_quantity'));

            return;
        }

        const reason = scrapReasonInput.trim();

        submitEvent(
            'record_scrap',
            {
                scrap_qty: qty,
                ...(reason !== '' ? { scrap_reason_code: reason } : {}),
                ...(scannedRaw !== '' ? { scanned_gs1_raw: scannedRaw } : {}),
            },
            'mes.ui.toast.scrap_success',
        );
    };

    const handleScanMaterial = () => {
        if (!canOperate) {
            return;
        }

        if (scannedRaw === '') {
            toast.error(t('mes.ui.gs1_error_required'));

            return;
        }

        if (!parsedScan?.valid || !parsedScan.lot_number) {
            toast.error(t('mes.ui.gs1_error_invalid'));

            return;
        }

        submitEvent(
            'scan_material',
            { scanned_gs1_raw: scannedRaw },
            'mes.ui.toast.scan_success',
        );
    };

    const handleCompleteOperation = () => {
        if (!canOperate || !canComplete) {
            return;
        }

        if (eventOrderId === null || eventWorkCenterId === null) {
            return;
        }

        operationMutation.mutate({
            kind: 'event',
            payload: {
                client_event_uuid: newClientEventUuid(),
                production_order_id: eventOrderId,
                work_center_id: eventWorkCenterId,
                event_type: 'complete_order',
            },
            eventType: 'complete_order',
            successKey: 'mes.ui.toast.complete_success',
        });
    };

    const handleFinalizeOrder = (order: MesOrder) => {
        if (!canComplete) {
            return;
        }

        const workCenterId =
            stationSession?.production_order_id === order.id
                ? stationSession.work_center_id
                : workCenterFilterId;
        const payload: MesCompleteOrderPayload = {
            client_event_uuid: newClientEventUuid(),
            ...(workCenterId !== null ? { work_center_id: workCenterId } : {}),
        };

        operationMutation.mutate({
            kind: 'complete',
            orderUlid: order.ulid,
            payload,
            eventType: 'complete_order',
            successKey: 'mes.ui.toast.finalize_success',
        });
    };

    const handleRetryPending = () => {
        if (!pendingEvent) {
            return;
        }

        operationMutation.mutate(pendingEvent);
    };

    const handleDiscardPending = () => {
        setPendingEvent(null);
        clearPendingEvent();
    };

    return (
        <>
            <Helmet>
                <title>{t('mes.ui.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.mes'), href: '/mes' },
                ]}
            >
                <div
                    className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-3 max-md:py-3"
                    data-testid="mes-page"
                >
                    <PageHeader
                        title={t('mes.ui.title')}
                        description={t('mes.ui.description')}
                        actionsClassName="sm:shrink-0"
                        actions={
                            <div className="flex w-full justify-end sm:w-auto">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    className="max-md:h-11"
                                    onClick={() => void indexQuery.refetch()}
                                    disabled={indexQuery.isFetching}
                                    data-testid="mes-refresh-button"
                                >
                                    <RefreshCw />
                                    {t('mes.ui.refresh')}
                                </Button>
                            </div>
                        }
                    />

                    {indexQuery.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('mes.ui.load_error')}
                        >
                            {t('mes.ui.load_error_hint')}
                        </PageBanner>
                    ) : null}

                    {pendingEvent ? (
                        <PageBanner
                            tone="warning"
                            title={t('mes.ui.pending_retry_title')}
                            action={
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        className="min-h-14"
                                        onClick={handleRetryPending}
                                        disabled={isMutating}
                                        data-testid="mes-retry-event"
                                    >
                                        {t('mes.ui.retry')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="min-h-14"
                                        onClick={handleDiscardPending}
                                        disabled={isMutating}
                                        data-testid="mes-discard-event"
                                    >
                                        {t('mes.ui.discard_retry')}
                                    </Button>
                                </div>
                            }
                        >
                            {t('mes.ui.pending_retry_description', {
                                event: eventTypeLabel(
                                    t,
                                    pendingEvent.eventType,
                                ),
                            })}
                        </PageBanner>
                    ) : null}

                    <div
                        className="grid grid-cols-2 gap-3 max-md:gap-2 lg:grid-cols-4"
                        data-testid="mes-kpi-strip"
                    >
                        <KpiCard
                            label={t('mes.ui.kpi_orders')}
                            value={String(queueOrders.length)}
                            testId="mes-kpi-orders"
                        />
                        <KpiCard
                            label={t('mes.ui.kpi_sessions')}
                            value={String(sessions.length)}
                            testId="mes-kpi-sessions"
                        />
                        <KpiCard
                            label={t('mes.ui.kpi_good')}
                            value={formatQuantity(totalGood)}
                            testId="mes-kpi-good"
                        />
                        <KpiCard
                            label={t('mes.ui.kpi_scrap')}
                            value={formatQuantity(totalScrap)}
                            testId="mes-kpi-scrap"
                        />
                    </div>

                    <div className="grid min-w-0 gap-4 max-md:gap-3 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)] xl:items-start">
                        <div className="flex min-w-0 flex-col gap-4 max-md:gap-3">
                            <Card
                                className="min-w-0 gap-4 py-4 max-md:gap-3 max-md:py-3"
                                data-testid="mes-queue-list"
                            >
                                <CardHeader className="min-w-0 px-4 max-md:px-3">
                                    <div className="flex min-w-0 flex-col gap-3 max-md:gap-2 sm:flex-row sm:items-start sm:justify-between">
                                        <div className="min-w-0 space-y-1">
                                            <CardTitle className="text-base">
                                                {t('mes.ui.queue_title')}
                                            </CardTitle>
                                            <CardDescription className="max-md:text-xs max-md:leading-snug">
                                                {t('mes.ui.queue_description')}
                                            </CardDescription>
                                        </div>
                                        <div className="w-full min-w-0 space-y-1 sm:w-56">
                                            <Label
                                                htmlFor="mes-work-center-filter"
                                                className="max-md:sr-only"
                                            >
                                                {t('mes.ui.work_center')}
                                            </Label>
                                            <Select
                                                value={workCenterFilter}
                                                onValueChange={(value) => {
                                                    setWorkCenterFilter(value);
                                                    setSelectedSessionUlid(
                                                        null,
                                                    );
                                                    setSessionSnapshot(null);
                                                }}
                                            >
                                                <SelectTrigger
                                                    id="mes-work-center-filter"
                                                    data-testid="mes-work-center-filter"
                                                    className="max-md:h-11"
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'mes.ui.work_center',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem
                                                        value={ALL_WORK_CENTERS}
                                                    >
                                                        {t(
                                                            'mes.ui.all_work_centers',
                                                        )}
                                                    </SelectItem>
                                                    {workCenters.map(
                                                        (center) => (
                                                            <SelectItem
                                                                key={
                                                                    center.ulid
                                                                }
                                                                value={String(
                                                                    center.id,
                                                                )}
                                                            >
                                                                {center.code} ·{' '}
                                                                {center.name}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    </div>
                                </CardHeader>
                                <CardContent className="min-w-0 space-y-3 px-4 max-md:px-3">
                                    <Tabs
                                        value={queueStatus}
                                        onValueChange={(value) =>
                                            setQueueStatus(value as QueueStatus)
                                        }
                                    >
                                        <TabsList className="max-w-full justify-start overflow-x-auto max-md:group-data-[orientation=horizontal]/tabs:h-auto">
                                            <TabsTrigger
                                                value="all"
                                                className="max-md:min-h-11"
                                            >
                                                {t('mes.ui.queue_all')}
                                            </TabsTrigger>
                                            <TabsTrigger
                                                value="released"
                                                className="max-md:min-h-11"
                                            >
                                                {t('mes.ui.queue_released')}
                                            </TabsTrigger>
                                            <TabsTrigger
                                                value="in_progress"
                                                className="max-md:min-h-11"
                                            >
                                                {t('mes.ui.queue_in_progress')}
                                            </TabsTrigger>
                                        </TabsList>
                                    </Tabs>
                                    {indexQuery.isLoading ? (
                                        <p className="py-6 text-sm text-muted-foreground">
                                            {t('mes.ui.loading')}
                                        </p>
                                    ) : queueOrders.length === 0 ? (
                                        <p className="py-6 text-sm text-muted-foreground">
                                            {t('mes.ui.empty_queue')}
                                        </p>
                                    ) : (
                                        <>
                                            <div className="hidden min-w-0 md:block">
                                                <Table>
                                                    <TableHeader>
                                                        <TableRow>
                                                            <TableHead>
                                                                {t(
                                                                    'mes.ui.column_order',
                                                                )}
                                                            </TableHead>
                                                            <TableHead>
                                                                {t(
                                                                    'mes.ui.column_product',
                                                                )}
                                                            </TableHead>
                                                            <TableHead>
                                                                {t(
                                                                    'mes.ui.column_status',
                                                                )}
                                                            </TableHead>
                                                            <TableHead className="text-right">
                                                                {t(
                                                                    'mes.ui.column_quantity',
                                                                )}
                                                            </TableHead>
                                                            <TableHead className="text-right">
                                                                {t(
                                                                    'mes.ui.column_actions',
                                                                )}
                                                            </TableHead>
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {queueOrders.map(
                                                            (order) => {
                                                                const selected =
                                                                    effectiveOrder?.ulid ===
                                                                    order.ulid;

                                                                return (
                                                                    <TableRow
                                                                        key={
                                                                            order.ulid
                                                                        }
                                                                        data-state={
                                                                            selected
                                                                                ? 'selected'
                                                                                : undefined
                                                                        }
                                                                    >
                                                                        <TableCell>
                                                                            <div className="min-w-0 space-y-0.5">
                                                                                <p className="font-medium">
                                                                                    {
                                                                                        order.order_number
                                                                                    }
                                                                                </p>
                                                                                <p className="text-xs text-muted-foreground">
                                                                                    {order
                                                                                        .product
                                                                                        ?.code ??
                                                                                        '—'}
                                                                                </p>
                                                                            </div>
                                                                        </TableCell>
                                                                        <TableCell className="max-w-48 break-words whitespace-normal">
                                                                            {order
                                                                                .product
                                                                                ?.name ??
                                                                                t(
                                                                                    'mes.ui.unknown_product',
                                                                                )}
                                                                        </TableCell>
                                                                        <TableCell>
                                                                            <Badge
                                                                                variant={orderStatusVariant(
                                                                                    order.status,
                                                                                )}
                                                                            >
                                                                                {t(
                                                                                    statusLabelKey(
                                                                                        order.status,
                                                                                    ),
                                                                                )}
                                                                            </Badge>
                                                                        </TableCell>
                                                                        <TableCell className="text-right tabular-nums">
                                                                            <div className="space-y-0.5">
                                                                                <p className="font-medium">
                                                                                    {formatQuantity(
                                                                                        order.quantity,
                                                                                    )}
                                                                                </p>
                                                                                <p className="text-xs text-muted-foreground">
                                                                                    {t(
                                                                                        'mes.ui.completed_short',
                                                                                    )}

                                                                                    :{' '}
                                                                                    {formatQuantity(
                                                                                        order.quantity_completed,
                                                                                    )}{' '}
                                                                                    ·{' '}
                                                                                    {t(
                                                                                        'mes.ui.scrap_short',
                                                                                    )}

                                                                                    :{' '}
                                                                                    {formatQuantity(
                                                                                        order.quantity_scrapped,
                                                                                    )}
                                                                                </p>
                                                                            </div>
                                                                        </TableCell>
                                                                        <TableCell className="text-right">
                                                                            <Button
                                                                                type="button"
                                                                                variant={
                                                                                    selected
                                                                                        ? 'secondary'
                                                                                        : 'outline'
                                                                                }
                                                                                aria-pressed={
                                                                                    selected
                                                                                }
                                                                                className={
                                                                                    TOUCH_ROW_ACTION_CLASS
                                                                                }
                                                                                onClick={() => {
                                                                                    setSelectedOrderUlid(
                                                                                        order.ulid,
                                                                                    );
                                                                                    setSelectedSessionUlid(
                                                                                        null,
                                                                                    );
                                                                                    setSessionSnapshot(
                                                                                        null,
                                                                                    );
                                                                                }}
                                                                                data-testid={`mes-select-order-${order.ulid}`}
                                                                            >
                                                                                {selected ? (
                                                                                    <Check />
                                                                                ) : null}
                                                                                {t(
                                                                                    selected
                                                                                        ? 'mes.ui.selected'
                                                                                        : 'mes.ui.select_order',
                                                                                )}
                                                                            </Button>
                                                                        </TableCell>
                                                                    </TableRow>
                                                                );
                                                            },
                                                        )}
                                                    </TableBody>
                                                </Table>
                                            </div>
                                            <div className="space-y-2 md:hidden">
                                                {queueOrders.map((order) => {
                                                    const selected =
                                                        effectiveOrder?.ulid ===
                                                        order.ulid;

                                                    return (
                                                        <Card
                                                            key={order.ulid}
                                                            className="min-w-0 gap-3 bg-secondary py-3"
                                                        >
                                                            <CardContent className="min-w-0 space-y-3 px-3">
                                                                <div className="flex min-w-0 items-start justify-between gap-2">
                                                                    <div className="min-w-0 space-y-0.5">
                                                                        <p className="font-medium">
                                                                            {
                                                                                order.order_number
                                                                            }
                                                                        </p>
                                                                        <p className="text-xs break-words text-muted-foreground">
                                                                            {order
                                                                                .product
                                                                                ?.code ??
                                                                                '—'}{' '}
                                                                            ·{' '}
                                                                            {order
                                                                                .product
                                                                                ?.name ??
                                                                                t(
                                                                                    'mes.ui.unknown_product',
                                                                                )}
                                                                        </p>
                                                                    </div>
                                                                    <Badge
                                                                        variant={orderStatusVariant(
                                                                            order.status,
                                                                        )}
                                                                    >
                                                                        {t(
                                                                            statusLabelKey(
                                                                                order.status,
                                                                            ),
                                                                        )}
                                                                    </Badge>
                                                                </div>
                                                                <div className="flex flex-wrap items-center justify-between gap-2 text-sm tabular-nums">
                                                                    <span className="text-muted-foreground">
                                                                        {t(
                                                                            'mes.ui.column_quantity',
                                                                        )}
                                                                    </span>
                                                                    <span className="text-right font-medium">
                                                                        {formatQuantity(
                                                                            order.quantity,
                                                                        )}
                                                                        <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                                            {t(
                                                                                'mes.ui.completed_short',
                                                                            )}
                                                                            :{' '}
                                                                            {formatQuantity(
                                                                                order.quantity_completed,
                                                                            )}{' '}
                                                                            ·{' '}
                                                                            {t(
                                                                                'mes.ui.scrap_short',
                                                                            )}
                                                                            :{' '}
                                                                            {formatQuantity(
                                                                                order.quantity_scrapped,
                                                                            )}
                                                                        </span>
                                                                    </span>
                                                                </div>
                                                                <Button
                                                                    type="button"
                                                                    variant={
                                                                        selected
                                                                            ? 'secondary'
                                                                            : 'outline'
                                                                    }
                                                                    aria-pressed={
                                                                        selected
                                                                    }
                                                                    className="min-h-14 w-full"
                                                                    onClick={() => {
                                                                        setSelectedOrderUlid(
                                                                            order.ulid,
                                                                        );
                                                                        setSelectedSessionUlid(
                                                                            null,
                                                                        );
                                                                        setSessionSnapshot(
                                                                            null,
                                                                        );
                                                                    }}
                                                                    data-testid={`mes-select-order-mobile-${order.ulid}`}
                                                                >
                                                                    {t(
                                                                        selected
                                                                            ? 'mes.ui.selected'
                                                                            : 'mes.ui.select_order',
                                                                    )}
                                                                </Button>
                                                            </CardContent>
                                                        </Card>
                                                    );
                                                })}
                                            </div>
                                        </>
                                    )}
                                </CardContent>
                            </Card>

                            <Card
                                className="min-w-0 gap-4 py-4 max-md:gap-3 max-md:py-3"
                                data-testid="mes-gs1-scan"
                            >
                                <CardHeader className="px-4 max-md:px-3">
                                    <CardTitle className="text-base">
                                        {t('mes.ui.gs1_title')}
                                    </CardTitle>
                                    <CardDescription className="max-md:text-xs max-md:leading-snug">
                                        {t('mes.ui.gs1_description')}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="min-w-0 space-y-3 px-4 max-md:space-y-2 max-md:px-3">
                                    <div className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-end">
                                        <div className="min-w-0 flex-1 space-y-1.5">
                                            <Label htmlFor="mes-gs1-scan-input">
                                                {t('mes.ui.gs1_label')}
                                            </Label>
                                            <Input
                                                id="mes-gs1-scan-input"
                                                data-testid="mes-gs1-scan-input"
                                                value={scanValue}
                                                onChange={(event) =>
                                                    setScanValue(
                                                        event.target.value,
                                                    )
                                                }
                                                onKeyDown={(event) => {
                                                    if (event.key === 'Enter') {
                                                        event.preventDefault();
                                                        handleScanMaterial();
                                                    }
                                                }}
                                                placeholder={t(
                                                    'mes.ui.gs1_placeholder',
                                                )}
                                                autoComplete="off"
                                                spellCheck={false}
                                                className="h-14 font-mono max-md:h-11 xl:not-any-pointer-coarse:h-10"
                                            />
                                        </div>
                                        <div className="flex min-w-0 flex-wrap gap-2 sm:flex-nowrap">
                                            <Button
                                                type="button"
                                                className={cn(
                                                    TOUCH_ACTION_CLASS,
                                                    'flex-auto sm:flex-none',
                                                )}
                                                onClick={handleScanMaterial}
                                                disabled={
                                                    !canOperate ||
                                                    !parsedScan?.valid ||
                                                    !parsedScan.lot_number ||
                                                    eventOrderId === null ||
                                                    eventWorkCenterId ===
                                                        null ||
                                                    isMutating
                                                }
                                                data-testid="mes-gs1-scan-button"
                                            >
                                                <ScanBarcode />
                                                {t('mes.ui.gs1_scan_material')}
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                className={TOUCH_ACTION_CLASS}
                                                onClick={() => setScanValue('')}
                                                disabled={scanValue === ''}
                                                data-testid="mes-gs1-clear-button"
                                            >
                                                {t('mes.ui.gs1_clear')}
                                            </Button>
                                        </div>
                                    </div>
                                    <div
                                        className="min-w-0"
                                        data-testid="mes-gs1-preview"
                                    >
                                        {parsedScan === null ? (
                                            <p className="text-sm text-muted-foreground max-md:text-xs">
                                                {t('mes.ui.gs1_empty')}
                                            </p>
                                        ) : (
                                            <div className="space-y-3">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge
                                                        variant={
                                                            parsedScan.valid
                                                                ? 'success'
                                                                : 'destructive-soft'
                                                        }
                                                        data-testid="mes-gs1-validity"
                                                    >
                                                        {t(
                                                            parsedScan.valid
                                                                ? 'mes.ui.gs1_valid'
                                                                : 'mes.ui.gs1_invalid',
                                                        )}
                                                    </Badge>
                                                    {scannedRaw !== '' ? (
                                                        <Badge variant="outline">
                                                            {t(
                                                                'mes.ui.gs1_attached',
                                                            )}
                                                        </Badge>
                                                    ) : null}
                                                    {!parsedScan.valid &&
                                                    parsedScan.error ? (
                                                        <span className="text-xs text-muted-foreground">
                                                            {parsedScan.error}
                                                        </span>
                                                    ) : null}
                                                </div>
                                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                                    <Gs1Field
                                                        label={t(
                                                            'mes.ui.gs1_gtin',
                                                        )}
                                                        value={
                                                            parsedScan.gtin ??
                                                            '—'
                                                        }
                                                        testId="mes-gs1-gtin"
                                                    />
                                                    <Gs1Field
                                                        label={t(
                                                            'mes.ui.gs1_lot',
                                                        )}
                                                        value={
                                                            parsedScan.lot_number ??
                                                            '—'
                                                        }
                                                        testId="mes-gs1-lot"
                                                    />
                                                    <Gs1Field
                                                        label={t(
                                                            'mes.ui.gs1_expiry',
                                                        )}
                                                        value={formatDateOnly(
                                                            parsedScan.expiry_date,
                                                        )}
                                                        testId="mes-gs1-expiry"
                                                    />
                                                    <Gs1Field
                                                        label={t(
                                                            'mes.ui.gs1_quantity',
                                                        )}
                                                        value={
                                                            parsedScan.quantity !==
                                                            null
                                                                ? formatQuantity(
                                                                      parsedScan.quantity,
                                                                  )
                                                                : '—'
                                                        }
                                                        testId="mes-gs1-quantity"
                                                        numeric
                                                    />
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        <div className="flex min-w-0 flex-col gap-4 max-md:gap-3">
                            <Card
                                className="min-w-0 gap-4 py-4 max-md:gap-3 max-md:py-3"
                                data-testid="mes-operator-station"
                            >
                                <CardHeader className="px-4 max-md:px-3">
                                    <CardTitle className="text-base">
                                        {t('mes.ui.operator_station')}
                                    </CardTitle>
                                    <CardDescription>
                                        {stationWorkCenter
                                            ? `${stationWorkCenter.code} · ${stationWorkCenter.name}`
                                            : t('mes.ui.no_work_center')}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="min-w-0 space-y-4 px-4 max-md:space-y-3 max-md:px-3">
                                    {stationOrder ? (
                                        <div className="min-w-0 space-y-2 rounded-lg bg-secondary p-3">
                                            <div className="flex min-w-0 flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="font-medium">
                                                        {
                                                            stationOrder.order_number
                                                        }
                                                    </p>
                                                    <p className="text-xs break-words text-muted-foreground">
                                                        {stationOrder.product
                                                            ?.code ?? '—'}{' '}
                                                        ·{' '}
                                                        {stationOrder.product
                                                            ?.name ??
                                                            t(
                                                                'mes.ui.unknown_product',
                                                            )}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant={orderStatusVariant(
                                                        stationOrder.status,
                                                    )}
                                                >
                                                    {t(
                                                        statusLabelKey(
                                                            stationOrder.status,
                                                        ),
                                                    )}
                                                </Badge>
                                            </div>
                                            <div className="grid grid-cols-3 gap-2 text-sm">
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'mes.ui.column_quantity',
                                                        )}
                                                    </p>
                                                    <p className="font-medium break-words tabular-nums">
                                                        {formatQuantity(
                                                            stationOrder.quantity,
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'mes.ui.column_completed',
                                                        )}
                                                    </p>
                                                    <p className="font-medium break-words tabular-nums">
                                                        {formatQuantity(
                                                            stationOrder.quantity_completed,
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'mes.ui.column_scrapped',
                                                        )}
                                                    </p>
                                                    <p className="font-medium break-words tabular-nums">
                                                        {formatQuantity(
                                                            stationOrder.quantity_scrapped,
                                                        )}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">
                                            {t('mes.ui.no_order_selected')}
                                        </p>
                                    )}

                                    {stationSession ? (
                                        <div
                                            className="min-w-0 space-y-3 rounded-lg bg-secondary p-3"
                                            data-testid="mes-session-summary"
                                        >
                                            <div className="flex min-w-0 flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="font-medium">
                                                        {t('mes.ui.session')} #
                                                        {stationSession.id}
                                                        {stationWorkCenter
                                                            ? ` · ${stationWorkCenter.code}`
                                                            : ''}
                                                    </p>
                                                    <p
                                                        className="font-mono text-xs break-all text-muted-foreground"
                                                        title={
                                                            stationSession.ulid
                                                        }
                                                    >
                                                        #
                                                        {stationSession.ulid.slice(
                                                            -8,
                                                        )}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant={sessionStatusVariant(
                                                        stationSession.status,
                                                    )}
                                                >
                                                    {t(
                                                        statusLabelKey(
                                                            stationSession.status,
                                                        ),
                                                    )}
                                                </Badge>
                                            </div>
                                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-2">
                                                <StatBlock
                                                    label={t(
                                                        'mes.ui.started_at',
                                                    )}
                                                    value={formatDateTime(
                                                        stationSession.started_at,
                                                        { fallback: '—' },
                                                    )}
                                                />
                                                <StatBlock
                                                    label={t('mes.ui.elapsed')}
                                                    value={t('mes.ui.minutes', {
                                                        minutes: String(
                                                            formatMinutes(
                                                                stationSession.accumulated_active_seconds,
                                                            ),
                                                        ),
                                                    })}
                                                    numeric
                                                />
                                                <StatBlock
                                                    label={t(
                                                        'mes.ui.reported_good',
                                                    )}
                                                    value={formatQuantity(
                                                        stationSession.reported_good_qty,
                                                    )}
                                                    numeric
                                                />
                                                <StatBlock
                                                    label={t(
                                                        'mes.ui.reported_scrap',
                                                    )}
                                                    value={formatQuantity(
                                                        stationSession.reported_scrap_qty,
                                                    )}
                                                    numeric
                                                />
                                            </div>
                                        </div>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">
                                            {t('mes.ui.no_active_session')}
                                        </p>
                                    )}

                                    {!canOperate ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'mes.ui.permission_operate_required',
                                            )}
                                        </p>
                                    ) : null}
                                    {stationOrder &&
                                    stationOrder.status !== 'in_progress' ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'mes.ui.complete_requires_in_progress',
                                            )}
                                        </p>
                                    ) : null}

                                    <div className="space-y-3">
                                        <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                                            {stationSession?.status ===
                                            'active' ? (
                                                <>
                                                    <Button
                                                        type="button"
                                                        className={cn(
                                                            TOUCH_ACTION_CLASS,
                                                            'w-full sm:col-span-2',
                                                        )}
                                                        onClick={openGoodDialog}
                                                        disabled={
                                                            !canOperate ||
                                                            isMutating
                                                        }
                                                        data-testid="mes-good-output-button"
                                                    >
                                                        {t(
                                                            'mes.ui.add_good_output',
                                                        )}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        className={cn(
                                                            TOUCH_ACTION_CLASS,
                                                            'w-full',
                                                        )}
                                                        onClick={() =>
                                                            setScrapDialogOpen(
                                                                true,
                                                            )
                                                        }
                                                        disabled={
                                                            !canOperate ||
                                                            isMutating
                                                        }
                                                        data-testid="mes-scrap-button"
                                                    >
                                                        {t('mes.ui.add_scrap')}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        className={cn(
                                                            TOUCH_ACTION_CLASS,
                                                            'w-full',
                                                        )}
                                                        onClick={handlePause}
                                                        disabled={
                                                            !canOperate ||
                                                            isMutating
                                                        }
                                                        data-testid="mes-pause-button"
                                                    >
                                                        {t('mes.ui.pause')}
                                                    </Button>
                                                </>
                                            ) : null}
                                            {stationSession?.status ===
                                            'paused' ? (
                                                <Button
                                                    type="button"
                                                    className={cn(
                                                        TOUCH_ACTION_CLASS,
                                                        'w-full sm:col-span-2',
                                                    )}
                                                    onClick={handleResume}
                                                    disabled={
                                                        !canOperate ||
                                                        isMutating
                                                    }
                                                    data-testid="mes-resume-button"
                                                >
                                                    {t('mes.ui.resume')}
                                                </Button>
                                            ) : null}
                                            {!stationSession ? (
                                                <Button
                                                    type="button"
                                                    className={cn(
                                                        TOUCH_ACTION_CLASS,
                                                        'w-full sm:col-span-2',
                                                    )}
                                                    onClick={handleStart}
                                                    disabled={
                                                        !canOperate ||
                                                        !stationOrder ||
                                                        eventWorkCenterId ===
                                                            null ||
                                                        isMutating
                                                    }
                                                    data-testid="mes-start-button"
                                                >
                                                    {t('mes.ui.start')}
                                                </Button>
                                            ) : null}
                                            {canFinishOperation ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className={cn(
                                                        TOUCH_ACTION_CLASS,
                                                        'h-auto w-full whitespace-normal sm:col-span-2',
                                                    )}
                                                    onClick={() =>
                                                        setCompleteOperationOpen(
                                                            true,
                                                        )
                                                    }
                                                    disabled={
                                                        !canComplete ||
                                                        !canCompleteOrder ||
                                                        isMutating
                                                    }
                                                    data-testid="mes-complete-operation-button"
                                                >
                                                    {t(
                                                        'mes.ui.complete_operation',
                                                    )}
                                                </Button>
                                            ) : null}
                                        </div>
                                        {canFinalizeOrder ? (
                                            <div className="border-t border-border pt-3">
                                                <Button
                                                    type="button"
                                                    variant="destructive-soft"
                                                    className={cn(
                                                        TOUCH_ACTION_CLASS,
                                                        'h-auto w-full whitespace-normal',
                                                    )}
                                                    onClick={() =>
                                                        setFinalizeOrder(
                                                            stationOrder,
                                                        )
                                                    }
                                                    disabled={
                                                        !canComplete ||
                                                        isMutating
                                                    }
                                                    data-testid="mes-finalize-order-button"
                                                >
                                                    {t(
                                                        'mes.ui.finalize_work_order',
                                                    )}
                                                </Button>
                                            </div>
                                        ) : null}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card
                                className="min-w-0 gap-4 py-4 max-md:gap-3 max-md:py-3"
                                data-testid="mes-event-timeline"
                            >
                                <CardHeader className="px-4 max-md:px-3">
                                    <CardTitle className="text-base">
                                        {t('mes.ui.timeline_title')}
                                    </CardTitle>
                                    <CardDescription>
                                        {t('mes.ui.timeline_description')}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="min-w-0 px-4 max-md:px-3">
                                    {recentLogs.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t('mes.ui.empty_logs')}
                                        </p>
                                    ) : (
                                        <div className="max-h-96 space-y-2 overflow-y-auto pr-1">
                                            {recentLogs
                                                .slice(0, 25)
                                                .map((log) => (
                                                    <div
                                                        key={log.ulid}
                                                        className="min-w-0 space-y-1 rounded-lg bg-secondary p-3"
                                                        data-testid="mes-event-row"
                                                    >
                                                        <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                                                            <Badge
                                                                variant={
                                                                    EVENT_BADGE_VARIANTS[
                                                                        log
                                                                            .event_type
                                                                    ] ??
                                                                    'neutral'
                                                                }
                                                            >
                                                                {eventTypeLabel(
                                                                    t,
                                                                    log.event_type,
                                                                )}
                                                            </Badge>
                                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                                {formatDateTime(
                                                                    log.occurred_at,
                                                                    {
                                                                        fallback:
                                                                            '—',
                                                                    },
                                                                )}
                                                            </span>
                                                        </div>
                                                        <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                                                            {Number(
                                                                log.good_qty,
                                                            ) > 0 ? (
                                                                <span className="tabular-nums">
                                                                    {t(
                                                                        'mes.ui.event_qty',
                                                                    )}
                                                                    :{' '}
                                                                    {formatQuantity(
                                                                        log.good_qty,
                                                                    )}
                                                                </span>
                                                            ) : null}
                                                            {Number(
                                                                log.scrap_qty,
                                                            ) > 0 ? (
                                                                <span className="tabular-nums">
                                                                    {t(
                                                                        'mes.ui.event_scrap',
                                                                    )}
                                                                    :{' '}
                                                                    {formatQuantity(
                                                                        log.scrap_qty,
                                                                    )}
                                                                </span>
                                                            ) : null}
                                                            {log.scrap_reason_code ? (
                                                                <span className="text-muted-foreground">
                                                                    {t(
                                                                        'mes.ui.scrap_reason',
                                                                    )}
                                                                    :{' '}
                                                                    {
                                                                        log.scrap_reason_code
                                                                    }
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                        {log.scanned_gs1_raw ? (
                                                            <p className="font-mono text-xs break-all text-muted-foreground">
                                                                {t(
                                                                    'mes.ui.event_lot',
                                                                )}
                                                                :{' '}
                                                                {parseGs1Barcode(
                                                                    log.scanned_gs1_raw,
                                                                ).lot_number ??
                                                                    log.scanned_gs1_raw}
                                                            </p>
                                                        ) : null}
                                                    </div>
                                                ))}
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                </div>
            </AppLayout>

            <Dialog open={goodDialogOpen} onOpenChange={setGoodDialogOpen}>
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-md"
                    data-testid="mes-good-output-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('mes.ui.dialog_good_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('mes.ui.dialog_good_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="mes-good-qty">
                            {t('mes.ui.quantity')}
                        </Label>
                        <Input
                            id="mes-good-qty"
                            data-testid="mes-good-qty-input"
                            type="number"
                            min="0"
                            step="any"
                            inputMode="decimal"
                            value={goodQtyInput}
                            onChange={(event) =>
                                setGoodQtyInput(event.target.value)
                            }
                            placeholder={t('mes.ui.quantity_placeholder')}
                            className="text-right tabular-nums"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            className="min-h-14"
                            onClick={() => setGoodDialogOpen(false)}
                            disabled={isMutating}
                        >
                            {t('mes.ui.cancel')}
                        </Button>
                        <Button
                            type="button"
                            className="min-h-14"
                            onClick={handleRecordOutput}
                            disabled={
                                !canOperate ||
                                isMutating ||
                                !isPositiveQuantity(goodQtyInput.trim())
                            }
                            data-testid="mes-good-qty-submit"
                        >
                            {t('mes.ui.record_output')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={scrapDialogOpen} onOpenChange={setScrapDialogOpen}>
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-md"
                    data-testid="mes-scrap-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('mes.ui.dialog_scrap_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('mes.ui.dialog_scrap_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="mes-scrap-qty">
                                {t('mes.ui.quantity')}
                            </Label>
                            <Input
                                id="mes-scrap-qty"
                                data-testid="mes-scrap-qty-input"
                                type="number"
                                min="0"
                                step="any"
                                inputMode="decimal"
                                value={scrapQtyInput}
                                onChange={(event) =>
                                    setScrapQtyInput(event.target.value)
                                }
                                placeholder={t('mes.ui.quantity_placeholder')}
                                className="text-right tabular-nums"
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="mes-scrap-reason">
                                {t('mes.ui.scrap_reason')}
                            </Label>
                            <Input
                                id="mes-scrap-reason"
                                data-testid="mes-scrap-reason-input"
                                value={scrapReasonInput}
                                onChange={(event) =>
                                    setScrapReasonInput(event.target.value)
                                }
                                placeholder={t(
                                    'mes.ui.scrap_reason_placeholder',
                                )}
                                maxLength={48}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            className="min-h-14"
                            onClick={() => setScrapDialogOpen(false)}
                            disabled={isMutating}
                        >
                            {t('mes.ui.cancel')}
                        </Button>
                        <Button
                            type="button"
                            className="min-h-14"
                            onClick={handleRecordScrap}
                            disabled={
                                !canOperate ||
                                isMutating ||
                                !isPositiveQuantity(scrapQtyInput.trim())
                            }
                            data-testid="mes-scrap-submit"
                        >
                            {t('mes.ui.record_scrap')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={completeOperationOpen}
                onOpenChange={setCompleteOperationOpen}
            >
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-md"
                    data-testid="mes-complete-operation-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('mes.ui.dialog_complete_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('mes.ui.dialog_complete_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            className="min-h-14"
                            onClick={() => setCompleteOperationOpen(false)}
                            disabled={isMutating}
                        >
                            {t('mes.ui.cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            className="min-h-14"
                            onClick={handleCompleteOperation}
                            disabled={
                                !canComplete || !canCompleteOrder || isMutating
                            }
                            data-testid="mes-complete-operation-confirm"
                        >
                            {t('mes.ui.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={finalizeOrder !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setFinalizeOrder(null);
                    }
                }}
            >
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-md"
                    data-testid="mes-finalize-order-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('mes.ui.dialog_finalize_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('mes.ui.dialog_finalize_description', {
                                order: finalizeOrder?.order_number ?? '',
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            className="min-h-14"
                            onClick={() => setFinalizeOrder(null)}
                            disabled={isMutating}
                        >
                            {t('mes.ui.cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            className="min-h-14"
                            onClick={() => {
                                if (finalizeOrder) {
                                    handleFinalizeOrder(finalizeOrder);
                                }
                            }}
                            disabled={!canComplete || isMutating}
                            data-testid="mes-finalize-order-confirm"
                        >
                            {t('mes.ui.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
