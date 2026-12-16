'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { PageHeader } from '@/components/common/PageHeader';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { SubcontractIssueDialog } from '@/components/manufacturing/SubcontractIssueDialog';
import { SubcontractOrderFormDialog } from '@/components/manufacturing/SubcontractOrderFormDialog';
import { SubcontractReceiveDialog } from '@/components/manufacturing/SubcontractReceiveDialog';
import {
    ManufacturingErrorAlert,
    ManufacturingSelectFilter,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    ManufacturingPaginatedResponse,
    SubcontractOrder,
    SubcontractOrderSummary,
} from '@/types/manufacturing-advanced';
import { createActionsColumn } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatDate, formatNumber } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import {
    ClipboardList,
    Factory,
    Handshake,
    PackageCheck,
    Plus,
} from 'lucide-react';
import { useMemo, useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const STATUSES = [
    'draft',
    'issued',
    'in_progress',
    'completed',
    'cancelled',
] as const;

type SubcontractListResponse =
    ManufacturingPaginatedResponse<SubcontractOrder> & {
        summary?: SubcontractOrderSummary;
    };

export default function SubcontractOrdersPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(15);

    const [statusFilter, setStatusFilter] = useState('');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<SubcontractOrder | null>(null);
    const [viewing, setViewing] = useState<SubcontractOrder | null>(null);
    const [issuing, setIssuing] = useState<SubcontractOrder | null>(null);
    const [receiving, setReceiving] = useState<SubcontractOrder | null>(null);

    const query = useQuery({
        queryKey: [
            'subcontract-orders',
            table.page,
            table.perPage,
            table.search,
            statusFilter,
        ],
        queryFn: async () => {
            const { data } = await axios.get<SubcontractListResponse>(
                '/api/subcontract-orders',
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        search: table.search === '' ? undefined : table.search,
                        status: statusFilter === '' ? undefined : statusFilter,
                    },
                },
            );

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: ['subcontract-orders'],
        });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post('/api/subcontract-orders', payload);
            } else {
                await axios.put(
                    `/api/subcontract-orders/${editing.ulid}`,
                    payload,
                );
            }
        },
        onSuccess: () => {
            toast.success(t('page.subcontract_orders.saved'));
            setDialogOpen(false);
            setEditing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const releaseMutation = useMutation({
        mutationFn: async (order: SubcontractOrder) => {
            await axios.post(`/api/subcontract-orders/${order.ulid}/release`);
        },
        onSuccess: () => {
            toast.success(t('page.subcontract_orders.released'));
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const cancelMutation = useMutation({
        mutationFn: async (order: SubcontractOrder) => {
            await axios.post(`/api/subcontract-orders/${order.ulid}/cancel`);
        },
        onSuccess: () => {
            toast.success(t('page.subcontract_orders.cancelled'));
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const issueMutation = useMutation({
        mutationFn: async ({
            order,
            payload,
        }: {
            order: SubcontractOrder;
            payload: Record<string, unknown>;
        }) => {
            await axios.post(
                `/api/subcontract-orders/${order.ulid}/issue`,
                payload,
            );
        },
        onSuccess: () => {
            toast.success(t('page.subcontract_orders.issue_saved'));
            setIssuing(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const receiveMutation = useMutation({
        mutationFn: async ({
            order,
            payload,
        }: {
            order: SubcontractOrder;
            payload: Record<string, unknown>;
        }) => {
            await axios.post(
                `/api/subcontract-orders/${order.ulid}/receive`,
                payload,
            );
        },
        onSuccess: () => {
            toast.success(t('page.subcontract_orders.receive_saved'));
            setReceiving(null);
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<SubcontractOrder>[]>(
        () => [
            {
                accessorKey: 'order_number',
                header: t('page.subcontract_orders.order_number'),
                meta: {
                    headerLabel: t('page.subcontract_orders.order_number'),
                    identity: true,
                    mobile: 'title',
                    mobileLabel: t('page.subcontract_orders.order_number'),
                },
                cell: ({ row }) => (
                    <div className="text-foreground font-medium">
                        {row.original.order_number}
                    </div>
                ),
            },
            {
                id: 'supplier',
                header: t('page.subcontract_orders.supplier'),
                meta: {
                    headerLabel: t('page.subcontract_orders.supplier'),
                    mobile: 'subtitle',
                    mobileLabel: t('page.subcontract_orders.supplier'),
                },
                cell: ({ row }) => (
                    <div className="max-w-48 truncate">
                        {row.original.supplier.name}
                    </div>
                ),
            },
            {
                id: 'branch',
                header: t('page.subcontract_orders.branch'),
                meta: {
                    headerLabel: t('page.subcontract_orders.branch'),
                    mobile: 'detail',
                    mobileLabel: t('page.subcontract_orders.branch'),
                },
                cell: ({ row }) => (
                    <div className="max-w-40 truncate">
                        {row.original.branch?.name ?? '—'}
                    </div>
                ),
            },
            {
                id: 'status',
                header: t('page.subcontract_orders.status'),
                meta: {
                    headerLabel: t('page.subcontract_orders.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.subcontract_orders.status'),
                },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'due_date',
                header: t('page.subcontract_orders.due_date'),
                meta: {
                    headerLabel: t('page.subcontract_orders.due_date'),
                    mobile: 'detail',
                    mobileLabel: t('page.subcontract_orders.due_date'),
                },
                cell: ({ row }) => (
                    <div className="whitespace-nowrap text-xs">
                        {formatDate(row.original.due_date, { fallback: '—' })}
                    </div>
                ),
            },
            {
                id: 'totals',
                header: t('page.subcontract_orders.totals'),
                meta: {
                    headerLabel: t('page.subcontract_orders.totals'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.subcontract_orders.totals'),
                },
                cell: ({ row }) => (
                    <div className="text-right text-xs tabular-nums">
                        <div>
                            {t('page.subcontract_orders.sent')}:{' '}
                            {formatNumber(row.original.totals.quantity_sent, {
                                maximumFractionDigits: 4,
                            })}
                        </div>
                        <div className="text-muted-foreground">
                            {t('page.subcontract_orders.remaining')}:{' '}
                            {formatNumber(
                                row.original.totals.quantity_remaining,
                                { maximumFractionDigits: 4 },
                            )}
                        </div>
                    </div>
                ),
            },
            createActionsColumn<SubcontractOrder>({
                onView: (order) => setViewing(order),
                onEdit: (order) => {
                    setEditing(order);
                    setDialogOpen(true);
                },
                canEdit: (order) =>
                    can('subcontract_order.edit') && order.status === 'draft',
            }),
        ],
        [can, t],
    );

    const summary = query.data?.summary;

    const openCreate = () => {
        setEditing(null);
        setDialogOpen(true);
    };

    const extraActions = (order: SubcontractOrder): ReactNode[] => {
        const items: ReactNode[] = [];
        const canManage = can('subcontract_order.edit');

        if (canManage && order.status === 'draft') {
            items.push(
                <DropdownMenuItem
                    key="release"
                    onClick={() => releaseMutation.mutate(order)}
                >
                    {t('page.subcontract_orders.release')}
                </DropdownMenuItem>,
            );
        }

        if (
            canManage &&
            (order.status === 'issued' || order.status === 'in_progress')
        ) {
            items.push(
                <DropdownMenuItem key="issue" onClick={() => setIssuing(order)}>
                    {t('page.subcontract_orders.issue')}
                </DropdownMenuItem>,
            );
        }

        if (
            can('subcontract_goods_receipt') &&
            order.status === 'in_progress'
        ) {
            items.push(
                <DropdownMenuItem
                    key="receive"
                    onClick={() => setReceiving(order)}
                >
                    {t('page.subcontract_orders.receive')}
                </DropdownMenuItem>,
            );
        }

        if (
            canManage &&
            (order.status === 'draft' || order.status === 'issued')
        ) {
            items.push(
                <DropdownMenuItem
                    key="cancel"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => cancelMutation.mutate(order)}
                >
                    {t('page.subcontract_orders.cancel')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.subcontract_orders.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('page.subcontract_orders.title')}
                    description={t('page.subcontract_orders.description')}
                    actions={
                        <Button
                            onClick={openCreate}
                            disabled={!can('subcontract_order.create')}
                        >
                            <Plus className="size-3.5" />
                            {t('page.subcontract_orders.add')}
                        </Button>
                    }
                />

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <KpiCard
                        title={t('page.subcontract_orders.summary_total')}
                        icon={ClipboardList}
                        formattedValue={String(summary?.total ?? 0)}
                        iconColor="text-primary"
                    />
                    <KpiCard
                        title={t('page.subcontract_orders.summary_draft')}
                        icon={Handshake}
                        formattedValue={String(summary?.draft ?? 0)}
                        iconColor="text-muted-foreground"
                    />
                    <KpiCard
                        title={t('page.subcontract_orders.summary_in_progress')}
                        icon={Factory}
                        formattedValue={String(summary?.in_progress ?? 0)}
                        iconColor="text-info"
                    />
                    <KpiCard
                        title={t('page.subcontract_orders.summary_completed')}
                        icon={PackageCheck}
                        formattedValue={String(summary?.completed ?? 0)}
                        iconColor="text-success"
                    />
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                    <ManufacturingSelectFilter
                        value={statusFilter}
                        onChange={(value) => {
                            setStatusFilter(value);
                            table.setPage(1);
                        }}
                        ariaLabel={t('page.subcontract_orders.status')}
                        allLabel={t('page.subcontract_orders.all_statuses')}
                        className="w-full sm:w-56"
                        options={STATUSES.map((status) => ({
                            value: status,
                            label: t(
                                `page.subcontract_orders.status_${status}`,
                            ),
                        }))}
                    />
                </div>

                {query.isError ? (
                    <ManufacturingErrorAlert
                        error={query.error}
                        onRetry={() => void query.refetch()}
                        title={t('page.subcontract_orders.load_error')}
                    />
                ) : null}

                <ManufacturingDataTable<SubcontractOrder>
                    columns={columns}
                    data={query.data?.data ?? []}
                    meta={query.data?.meta}
                    table={table}
                    isLoading={query.isLoading}
                    entityName={t('page.subcontract_orders.title')}
                    onEdit={
                        can('subcontract_order.edit')
                            ? (order) => {
                                  if (order.status !== 'draft') {
                                      return;
                                  }
                                  setEditing(order);
                                  setDialogOpen(true);
                              }
                            : undefined
                    }
                    getExtraActionItems={extraActions}
                    searchPlaceholder={t(
                        'page.subcontract_orders.search_placeholder',
                    )}
                    onResetFilters={() => {
                        table.resetSearch();
                        setStatusFilter('');
                    }}
                />
            </div>

            {dialogOpen ? (
                <SubcontractOrderFormDialog
                    record={editing}
                    isSaving={saveMutation.isPending}
                    onClose={() => {
                        setDialogOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) => saveMutation.mutate(payload)}
                />
            ) : null}

            {issuing !== null ? (
                <SubcontractIssueDialog
                    order={issuing}
                    isSaving={issueMutation.isPending}
                    onClose={() => setIssuing(null)}
                    onSubmit={(payload) =>
                        issueMutation.mutate({ order: issuing, payload })
                    }
                />
            ) : null}

            {receiving !== null ? (
                <SubcontractReceiveDialog
                    order={receiving}
                    isSaving={receiveMutation.isPending}
                    onClose={() => setReceiving(null)}
                    onSubmit={(payload) =>
                        receiveMutation.mutate({
                            order: receiving,
                            payload,
                        })
                    }
                />
            ) : null}

            {viewing !== null ? (
                <ViewModalShell
                    open
                    onClose={() => setViewing(null)}
                    title={viewing.order_number}
                    description={t('page.subcontract_orders.title')}
                >
                    <div className="grid gap-3 py-2 sm:grid-cols-2">
                        <ViewField
                            label={t('page.subcontract_orders.supplier')}
                            value={viewing.supplier.name}
                        />
                        <ViewField
                            label={t('page.subcontract_orders.branch')}
                            value={viewing.branch?.name ?? '—'}
                        />
                        <ViewField
                            label={t('page.subcontract_orders.status')}
                            value={
                                <ManufacturingStatusBadge
                                    status={viewing.status}
                                />
                            }
                        />
                        <ViewField
                            label={t('page.subcontract_orders.due_date')}
                            value={formatDate(viewing.due_date, {
                                fallback: '—',
                            })}
                        />
                        <ViewField
                            label={t('page.subcontract_orders.totals')}
                            value={`${t('page.subcontract_orders.sent')}: ${formatNumber(
                                viewing.totals.quantity_sent,
                                { maximumFractionDigits: 4 },
                            )} · ${t('page.subcontract_orders.remaining')}: ${formatNumber(
                                viewing.totals.quantity_remaining,
                                { maximumFractionDigits: 4 },
                            )}`}
                        />
                        {viewing.notes ? (
                            <ViewField
                                label={t('page.subcontract_orders.notes')}
                                value={viewing.notes}
                            />
                        ) : null}
                    </div>

                    {viewing.items.length > 0 ? (
                        <div className="mt-4 space-y-2">
                            <div className="text-muted-foreground text-xs font-medium">
                                {t('page.subcontract_orders.items')}
                            </div>
                            <div className="space-y-1">
                                {viewing.items.map((item) => (
                                    <div
                                        key={item.id}
                                        className="bg-secondary/40 flex justify-between gap-2 rounded-md px-3 py-2 text-sm"
                                    >
                                        <span className="min-w-0 truncate">
                                            {item.product.code} —{' '}
                                            {item.product.name}
                                        </span>
                                        <span className="shrink-0 tabular-nums">
                                            {formatNumber(item.quantity_sent, {
                                                maximumFractionDigits: 4,
                                            })}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ) : null}
                </ViewModalShell>
            ) : null}
        </AppLayout>
    );
}
