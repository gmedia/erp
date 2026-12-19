'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal, Plus } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    SnapBiConnectionDialog,
    type SnapBiConnection,
} from '@/components/snap-bi/SnapBiConnectionDialog';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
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
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatDate, formatDateTime } from '@/utils/formatters';

const CONNECTIONS_KEY = ['snap-bi-connections'];
const PER_PAGE = 15;

interface SnapBiWebhookEvent {
    id: number;
    ulid: string;
    external_id: string;
    virtual_account_no: string | null;
    payment_request_id: string | null;
    status: string;
    error_message: string | null;
    created_at: string | null;
}

interface OpenReconciliation {
    ulid: string;
    period_start: string;
    period_end: string;
    account?: { code?: string; name?: string };
}

interface SnapBiOperationProps {
    connection: SnapBiConnection | null;
    onClose: () => void;
}

const EVENT_STATUSES = [
    'processed',
    'processed_unmatched',
    'quarantined_period_closed',
    'failed_retryable',
    'received',
];

function statusVariant(status: string): BadgeVariant {
    if (status === 'processed') return 'success';
    if (status === 'quarantined_period_closed') return 'warning';
    if (status === 'failed_retryable') return 'destructive-soft';
    if (status === 'processed_unmatched') return 'outline';

    return 'secondary';
}

function statusLabel(status: string, t: (key: string) => string): string {
    return EVENT_STATUSES.includes(status)
        ? t(`snap_bi.ui.status_${status}`)
        : t('snap_bi.ui.status_unknown');
}

function reconciliationLabel(item: OpenReconciliation): string {
    return `${item.account?.code ?? ''} ${item.account?.name ?? ''} · ${formatDate(item.period_start)} - ${formatDate(item.period_end)}`.trim();
}

function PullStatementDialog({
    connection,
    onClose,
}: Readonly<SnapBiOperationProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [reconciliationUlid, setReconciliationUlid] = useState('');
    const [fromDate, setFromDate] = useState(
        () => `${new Date().toISOString().slice(0, 7)}-01`,
    );
    const [toDate, setToDate] = useState(() =>
        new Date().toISOString().slice(0, 10),
    );

    const reconciliations = useQuery({
        queryKey: ['snap-bi-open-reconciliations'],
        enabled: connection !== null,
        queryFn: async () => {
            const { data } = await axios.get('/api/bank-reconciliations', {
                params: { status: 'in_progress', per_page: 100 },
            });

            return ((data as { data?: OpenReconciliation[] }).data ??
                []) as OpenReconciliation[];
        },
    });

    const pull = useMutation({
        mutationFn: async () => {
            const { data } = await axios.post(
                `/api/snap-bi/connections/${connection?.ulid}/pull-statement`,
                {
                    reconciliation_ulid: reconciliationUlid,
                    from_date: fromDate,
                    to_date: toDate,
                },
            );

            return (
                data as {
                    data: { imported_rows: number; skipped_duplicates: number };
                }
            ).data;
        },
        onSuccess: (result) => {
            toast.success(
                t('snap_bi.ui.pull_success', {
                    imported: String(result.imported_rows),
                    skipped: String(result.skipped_duplicates),
                }),
            );
            void queryClient.invalidateQueries({
                queryKey: ['snap-bi-connections'],
            });
            onClose();
        },
        onError: (error) => handleApiError(error, t('snap_bi.ui.pull_failed')),
    });

    const options = reconciliations.data ?? [];
    const selected = options.find((item) => item.ulid === reconciliationUlid);

    return (
        <Dialog
            open={connection !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent mobileFullscreen className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('snap_bi.ui.pull_title')}</DialogTitle>
                    <DialogDescription>
                        {connection?.name} · {t('snap_bi.ui.pull_description')}
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-3" data-testid="snap-bi-pull-dialog">
                    <div className="space-y-1.5">
                        <Label htmlFor="snap-bi-reconciliation">
                            {t('snap_bi.ui.pull_reconciliation')}
                        </Label>
                        <Select
                            value={reconciliationUlid}
                            onValueChange={setReconciliationUlid}
                        >
                            <SelectTrigger
                                id="snap-bi-reconciliation"
                                aria-label={t('snap_bi.ui.pull_reconciliation')}
                                data-testid="snap-bi-reconciliation-select"
                            >
                                <span className="flex-1 truncate text-left">
                                    {selected
                                        ? reconciliationLabel(selected)
                                        : t(
                                              'snap_bi.ui.pull_reconciliation_placeholder',
                                          )}
                                </span>
                            </SelectTrigger>
                            <SelectContent>
                                {options.map((item) => (
                                    <SelectItem
                                        key={item.ulid}
                                        value={item.ulid}
                                    >
                                        {reconciliationLabel(item)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {!reconciliations.isLoading && options.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                {t('snap_bi.ui.pull_reconciliation_empty')}
                            </p>
                        ) : null}
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="snap-bi-from-date">
                                {t('snap_bi.ui.pull_from_date')}
                            </Label>
                            <Input
                                id="snap-bi-from-date"
                                type="date"
                                value={fromDate}
                                onChange={(event) =>
                                    setFromDate(event.target.value)
                                }
                                data-testid="snap-bi-from-date"
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="snap-bi-to-date">
                                {t('snap_bi.ui.pull_to_date')}
                            </Label>
                            <Input
                                id="snap-bi-to-date"
                                type="date"
                                value={toDate}
                                onChange={(event) =>
                                    setToDate(event.target.value)
                                }
                                data-testid="snap-bi-to-date"
                            />
                        </div>
                    </div>
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        disabled={reconciliationUlid === '' || pull.isPending}
                        onClick={() => pull.mutate()}
                        data-testid="snap-bi-pull-submit"
                    >
                        {t('snap_bi.ui.pull_submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function WebhookEventsSheet({
    connection,
    onClose,
}: Readonly<SnapBiOperationProps>) {
    const { t } = useTranslation();
    const events = useQuery({
        queryKey: ['snap-bi-webhook-events', connection?.ulid],
        enabled: connection !== null,
        queryFn: async () => {
            const { data } = await axios.get(
                `/api/snap-bi/connections/${connection?.ulid}/webhook-events`,
                { params: { per_page: 50 } },
            );

            return ((data as { data?: SnapBiWebhookEvent[] }).data ??
                []) as SnapBiWebhookEvent[];
        },
    });
    const items = events.data ?? [];
    let state: string | null = null;

    if (events.isLoading) state = t('common.loading');
    else if (events.isError) state = t('snap_bi.ui.events_load_failed');
    else if (items.length === 0) state = t('snap_bi.ui.events_empty');

    return (
        <Sheet
            open={connection !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <SheetContent
                className="w-full sm:max-w-md"
                data-testid="snap-bi-events-sheet"
            >
                <SheetHeader>
                    <SheetTitle>{t('snap_bi.ui.events_title')}</SheetTitle>
                    <SheetDescription>
                        {connection?.name} ·{' '}
                        {t('snap_bi.ui.events_description')}
                    </SheetDescription>
                </SheetHeader>
                <div
                    className="min-h-0 flex-1 space-y-2 overflow-y-auto px-4 pb-4"
                    data-testid="snap-bi-events-list"
                >
                    {state !== null ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">
                            {state}
                        </p>
                    ) : (
                        items.map((event) => (
                            <article
                                key={event.ulid}
                                className="min-w-0 space-y-2 rounded-lg bg-card p-3"
                                data-testid="snap-bi-event-row"
                                data-status={event.status}
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0 space-y-0.5">
                                        <p className="truncate text-sm font-medium tabular-nums">
                                            {event.external_id}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground tabular-nums">
                                            {event.virtual_account_no ??
                                                t('snap_bi.ui.not_set')}
                                        </p>
                                    </div>
                                    <Badge
                                        variant={statusVariant(event.status)}
                                        data-testid="snap-bi-event-status"
                                    >
                                        {statusLabel(event.status, t)}
                                    </Badge>
                                </div>
                                <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                                    <div className="min-w-0">
                                        <dt className="text-muted-foreground">
                                            {t('snap_bi.ui.event_request_id')}
                                        </dt>
                                        <dd className="truncate tabular-nums">
                                            {event.payment_request_id ??
                                                t('snap_bi.ui.not_set')}
                                        </dd>
                                    </div>
                                    <div className="min-w-0">
                                        <dt className="text-muted-foreground">
                                            {t('snap_bi.ui.event_received_at')}
                                        </dt>
                                        <dd className="truncate tabular-nums">
                                            {event.created_at
                                                ? formatDateTime(
                                                      event.created_at,
                                                  )
                                                : t('snap_bi.ui.not_set')}
                                        </dd>
                                    </div>
                                </dl>
                                {event.error_message ? (
                                    <p className="text-xs break-words text-destructive-foreground">
                                        {event.error_message}
                                    </p>
                                ) : null}
                            </article>
                        ))
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

export default function SnapBiPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canView = can('snap_bi');
    const canManage = can('snap_bi.manage');
    const canSync = can('snap_bi.sync');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<SnapBiConnection | null>(null);
    const [statementFor, setStatementFor] = useState<SnapBiConnection | null>(
        null,
    );
    const [eventsFor, setEventsFor] = useState<SnapBiConnection | null>(null);
    const pageTitle = t('snap_bi.ui.title');

    const connections = useQuery({
        queryKey: [...CONNECTIONS_KEY, page, perPage],
        enabled: canView,
        queryFn: async () => {
            const { data } = await axios.get('/api/snap-bi/connections', {
                params: { page, per_page: perPage },
            });

            return data as {
                data: SnapBiConnection[];
                meta: {
                    current_page: number;
                    per_page: number;
                    total: number;
                    last_page: number;
                };
            };
        },
    });

    const save = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid?: string;
            payload: Record<string, unknown>;
        }) => {
            const response = ulid
                ? await axios.put(`/api/snap-bi/connections/${ulid}`, payload)
                : await axios.post('/api/snap-bi/connections', payload);

            return response.data;
        },
        onSuccess: (_data, variables) => {
            void queryClient.invalidateQueries({ queryKey: CONNECTIONS_KEY });
            toast.success(
                t(
                    variables.ulid
                        ? 'snap_bi.ui.updated_success'
                        : 'snap_bi.ui.created_success',
                ),
            );
            setFormOpen(false);
            setEditing(null);
        },
        onError: (error) => handleApiError(error, t('snap_bi.ui.save_failed')),
    });

    const balance = useMutation({
        mutationFn: async (connection: SnapBiConnection) => {
            const { data } = await axios.post(
                `/api/snap-bi/connections/${connection.ulid}/balance-inquiry`,
            );

            return data as {
                data?: {
                    balance?: {
                        availableBalance?: string;
                        ledgerBalance?: string;
                        currency?: string;
                    };
                };
            };
        },
        onSuccess: (result) => {
            const info = result.data?.balance ?? {};
            toast.success(
                t('snap_bi.ui.balance_success', {
                    available: String(info.availableBalance ?? '-'),
                    ledger: String(info.ledgerBalance ?? '-'),
                    currency: String(info.currency ?? ''),
                }),
            );
        },
        onError: (error) =>
            handleApiError(error, t('snap_bi.ui.balance_failed')),
    });

    const rows = connections.data?.data ?? [];
    const meta = connections.data?.meta;
    const currentPage = meta?.current_page ?? page;
    const pageSize = meta?.per_page ?? perPage;
    const total = meta?.total ?? 0;
    const pagination = {
        page: currentPage,
        per_page: pageSize,
        total,
        last_page: meta?.last_page ?? 1,
        from: total === 0 ? 0 : (currentPage - 1) * pageSize + 1,
        to: Math.min(total, currentPage * pageSize),
    };

    let stateMessage: string | null = null;

    if (!canView) stateMessage = t('snap_bi.ui.no_permission');
    else if (connections.isLoading) stateMessage = t('common.loading');
    else if (connections.isError) stateMessage = t('snap_bi.ui.load_failed');
    else if (rows.length === 0) stateMessage = t('snap_bi.ui.empty');

    const actionsFor = (connection: SnapBiConnection) => {
        const items: Array<{
            key: string;
            label: string;
            onClick: () => void;
        }> = [];

        if (canManage) {
            items.push({
                key: 'edit',
                label: t('snap_bi.ui.edit'),
                onClick: () => {
                    setEditing(connection);
                    setFormOpen(true);
                },
            });
        }
        if (canSync) {
            items.push({
                key: 'balance',
                label: t('snap_bi.ui.balance_inquiry'),
                onClick: () => balance.mutate(connection),
            });
            items.push({
                key: 'statement',
                label: t('snap_bi.ui.pull_statement'),
                onClick: () => setStatementFor(connection),
            });
        }
        items.push({
            key: 'events',
            label: t('snap_bi.ui.webhook_events'),
            onClick: () => setEventsFor(connection),
        });

        return items;
    };

    const renderActions = (connection: SnapBiConnection) => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t('snap_bi.ui.actions')}
                >
                    <MoreHorizontal className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>{t('snap_bi.ui.actions')}</DropdownMenuLabel>
                {actionsFor(connection).map((action) => (
                    <DropdownMenuItem key={action.key} onClick={action.onClick}>
                        {action.label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    const environmentBadge = (connection: SnapBiConnection) => (
        <Badge variant="outline">
            {connection.environment === 'production'
                ? t('snap_bi.ui.production')
                : t('snap_bi.ui.sandbox')}
        </Badge>
    );
    const modeBadge = (connection: SnapBiConnection) => (
        <Badge variant="outline">
            {connection.inbound_signature_mode === 'asymmetric_rsa'
                ? t('snap_bi.ui.mode_asymmetric_rsa')
                : t('snap_bi.ui.mode_symmetric_hmac')}
        </Badge>
    );
    const statusBadge = (connection: SnapBiConnection) => (
        <Badge variant={connection.is_active ? 'success' : 'secondary'}>
            {connection.is_active
                ? t('snap_bi.ui.active')
                : t('snap_bi.ui.inactive')}
        </Badge>
    );
    const lastSynced = (connection: SnapBiConnection) =>
        connection.last_synced_at
            ? formatDateTime(connection.last_synced_at)
            : t('snap_bi.ui.never_synced');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.snap_bi'), href: '/snap-bi' },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={pageTitle}
                        description={t('snap_bi.ui.description')}
                        actions={
                            canManage ? (
                                <Button
                                    onClick={() => {
                                        setEditing(null);
                                        setFormOpen(true);
                                    }}
                                    data-testid="snap-bi-add"
                                >
                                    <Plus />
                                    {t('snap_bi.ui.add_connection')}
                                </Button>
                            ) : undefined
                        }
                    />

                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={t('snap_bi.ui.no_permission')}
                        />
                    ) : null}

                    <div className="hidden rounded-xl bg-card md:block">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('snap_bi.ui.column_name')}
                                    </TableHead>
                                    <TableHead>
                                        {t('snap_bi.ui.column_environment')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('snap_bi.ui.column_account')}
                                    </TableHead>
                                    <TableHead>
                                        {t('snap_bi.ui.column_mode')}
                                    </TableHead>
                                    <TableHead>
                                        {t('snap_bi.ui.column_status')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('snap_bi.ui.column_last_synced')}
                                    </TableHead>
                                    <TableHead className="sticky right-0 bg-card text-right">
                                        {t('snap_bi.ui.column_actions')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {stateMessage !== null ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={7}
                                            className="py-8 text-center text-sm text-muted-foreground"
                                        >
                                            {stateMessage}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((connection) => (
                                        <TableRow
                                            key={connection.ulid}
                                            data-testid="snap-bi-row"
                                        >
                                            <TableCell>
                                                <div className="min-w-0 space-y-0.5">
                                                    <p className="truncate font-medium">
                                                        {connection.name}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {connection.base_url}
                                                    </p>
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                {environmentBadge(connection)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {connection.account_no}
                                            </TableCell>
                                            <TableCell>
                                                {modeBadge(connection)}
                                            </TableCell>
                                            <TableCell>
                                                {statusBadge(connection)}
                                            </TableCell>
                                            <TableCell className="text-right text-muted-foreground tabular-nums">
                                                {lastSynced(connection)}
                                            </TableCell>
                                            <TableCell className="sticky right-0 bg-card text-right">
                                                {renderActions(connection)}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>

                    <div
                        className="grid gap-2 md:hidden"
                        data-testid="snap-bi-cards"
                    >
                        {stateMessage !== null ? (
                            <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                {stateMessage}
                            </div>
                        ) : (
                            rows.map((connection) => (
                                <article
                                    key={connection.ulid}
                                    className="min-w-0 rounded-xl bg-card p-4"
                                    data-testid="snap-bi-row"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0 flex-1 space-y-0.5">
                                            <p className="truncate font-medium">
                                                {connection.name}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {connection.base_url}
                                            </p>
                                        </div>
                                        <div className="shrink-0">
                                            {renderActions(connection)}
                                        </div>
                                    </div>
                                    <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                        {statusBadge(connection)}
                                        {environmentBadge(connection)}
                                        {modeBadge(connection)}
                                    </div>
                                    <p className="mt-2 truncate text-xs text-muted-foreground tabular-nums">
                                        {connection.account_no} ·{' '}
                                        {lastSynced(connection)}
                                    </p>
                                </article>
                            ))
                        )}
                    </div>

                    {connections.data ? (
                        <DataTablePagination
                            pagination={pagination}
                            onPageChange={setPage}
                            onPageSizeChange={(size) => {
                                setPerPage(size);
                                setPage(1);
                            }}
                        />
                    ) : null}
                </div>
            </AppLayout>

            <SnapBiConnectionDialog
                open={formOpen}
                onOpenChange={(open) => {
                    setFormOpen(open);
                    if (!open) setEditing(null);
                }}
                entity={editing}
                isLoading={save.isPending}
                onSubmit={(payload) =>
                    save.mutate({ ulid: editing?.ulid, payload })
                }
            />
            <PullStatementDialog
                connection={statementFor}
                onClose={() => setStatementFor(null)}
            />
            <WebhookEventsSheet
                connection={eventsFor}
                onClose={() => setEventsFor(null)}
            />
        </>
    );
}
