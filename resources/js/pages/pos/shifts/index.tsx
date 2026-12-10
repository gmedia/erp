'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type { BreadcrumbItem } from '@/types';
import {
    createActionsColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

type ShiftStatus = 'open' | 'closing_review' | 'closed';

type PosShift = {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    branch_name: string | null;
    warehouse_id: number;
    pos_terminal_id: number;
    terminal_code: string | null;
    terminal_name: string | null;
    shift_number: string;
    cashier_user_id: number;
    cashier_name: string | null;
    closed_by_user_id: number | null;
    approved_variance_by_user_id: number | null;
    status: ShiftStatus;
    opened_at: string | null;
    closed_at: string | null;
    opening_cash_amount: string;
    expected_cash_amount: string;
    counted_cash_amount: string | null;
    cash_variance_amount: string;
    closing_journal_entry_id: number | null;
    notes: string | null;
};

type PosCashMovement = {
    ulid: string;
    movement_type: string;
    amount: string;
    counter_account_id: number;
    journal_entry_id: number | null;
    reason: string | null;
    created_by: number;
    created_at: string | null;
};

type ShiftDetail = PosShift & {
    report_type: 'x_report' | 'z_report';
    cash_sales_amount: string;
    cash_refunds_amount: string;
    cash_in_amount: string;
    cash_drop_amount: string;
    petty_expense_amount: string;
    movements: PosCashMovement[];
    generated_at: string;
};

type ListResponse = {
    data: PosShift[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

type DetailResponse = { data: ShiftDetail };

const ENDPOINT = '/api/pos/shifts';
const QUERY_KEY = ['pos-shifts'];

const STATUS_META: Record<ShiftStatus, { key: string; variant: BadgeVariant }> =
    {
        open: { key: 'page.pos_shifts.status_open', variant: 'info' },
        closing_review: {
            key: 'page.pos_shifts.status_closing_review',
            variant: 'warning',
        },
        closed: { key: 'page.pos_shifts.status_closed', variant: 'success' },
    };

const MOVEMENT_LABEL_KEYS: Record<string, string> = {
    opening_float: 'page.pos_shifts.movement_opening_float',
    cash_in: 'page.pos_shifts.movement_cash_in',
    cash_drop: 'page.pos_shifts.movement_cash_drop',
    petty_expense: 'page.pos_shifts.movement_petty_expense',
    closing_transfer: 'page.pos_shifts.movement_closing_transfer',
};

const TERMINAL_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.terminal',
    fallback: 'Terminal',
};
const BRANCH_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.branch',
    fallback: 'Branch',
};
const CASHIER_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.cashier',
    fallback: 'Cashier',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.status',
    fallback: 'Status',
};
const EXPECTED_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.expected_cash',
    fallback: 'Expected cash',
};
const VARIANCE_LABEL: TranslatableLabel = {
    key: 'page.pos_shifts.variance',
    fallback: 'Variance',
};

function ShiftStatusBadge({ status }: Readonly<{ status: ShiftStatus }>) {
    const { t } = useTranslation();
    const meta = STATUS_META[status] ?? STATUS_META.open;

    return <Badge variant={meta.variant}>{t(meta.key)}</Badge>;
}

function AmountRow({
    label,
    value,
    emphasis = false,
}: Readonly<{ label: string; value: string; emphasis?: boolean }>) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={
                    emphasis
                        ? 'font-semibold text-foreground tabular-nums'
                        : 'text-foreground tabular-nums'
                }
            >
                {formatCurrency(value)}
            </dd>
        </div>
    );
}

function ShiftDetailDialog({
    ulid,
    canApprove,
    currentUserId,
    isApproving,
    onClose,
    onApprove,
}: Readonly<{
    ulid: string;
    canApprove: boolean;
    currentUserId: number | null;
    isApproving: boolean;
    onClose: () => void;
    onApprove: (ulid: string) => void;
}>) {
    const { t } = useTranslation();
    const [confirmOpen, setConfirmOpen] = useState(false);

    const detailQuery = useQuery<DetailResponse>({
        queryKey: ['pos-shift', ulid],
        queryFn: async () => {
            const { data } = await axios.get<DetailResponse>(
                `${ENDPOINT}/${ulid}`,
            );

            return data;
        },
    });

    const shift = detailQuery.data?.data ?? null;
    const isOwnShift =
        shift !== null &&
        currentUserId !== null &&
        Number(shift.cashier_user_id) === Number(currentUserId);
    const canApproveNow =
        canApprove &&
        shift !== null &&
        shift.status === 'closing_review' &&
        !isOwnShift;

    return (
        <>
            <Dialog
                open
                onOpenChange={(open) => {
                    if (!open) {
                        onClose();
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {shift === null
                                ? t('page.pos_shifts.title')
                                : t('page.pos_shifts.detail_title', {
                                      number: shift.shift_number,
                                  })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('page.pos_shifts.detail_description')}
                        </DialogDescription>
                    </DialogHeader>

                    {detailQuery.isLoading ? (
                        <div className="space-y-3">
                            <Skeleton className="h-6 w-48" />
                            <Skeleton className="h-24 w-full" />
                            <Skeleton className="h-24 w-full" />
                        </div>
                    ) : detailQuery.isError || shift === null ? (
                        <div className="space-y-3 rounded-lg border border-destructive/30 bg-destructive-soft p-4">
                            <p className="text-sm text-destructive-foreground">
                                {t('page.pos_shifts.load_failed')}
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => void detailQuery.refetch()}
                            >
                                {t('page.pos_shifts.retry')}
                            </Button>
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <ShiftStatusBadge status={shift.status} />
                                <Badge variant="outline">
                                    {t(
                                        shift.report_type === 'z_report'
                                            ? 'page.pos_shifts.report_type_z'
                                            : 'page.pos_shifts.report_type_x',
                                    )}
                                </Badge>
                                <span className="text-sm text-muted-foreground">
                                    {shift.terminal_code ?? '-'} ·{' '}
                                    {shift.terminal_name ?? '-'}
                                </span>
                            </div>

                            <dl className="grid gap-2 rounded-lg border border-border bg-muted/40 p-4 sm:grid-cols-2">
                                <AmountRow
                                    label={t('page.pos_shifts.opening_cash')}
                                    value={shift.opening_cash_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_sales')}
                                    value={shift.cash_sales_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_refunds')}
                                    value={shift.cash_refunds_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_in')}
                                    value={shift.cash_in_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_drop')}
                                    value={shift.cash_drop_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.petty_expense')}
                                    value={shift.petty_expense_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.expected_cash')}
                                    value={shift.expected_cash_amount}
                                    emphasis
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.counted_cash')}
                                    value={shift.counted_cash_amount ?? ''}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.variance')}
                                    value={shift.cash_variance_amount}
                                    emphasis
                                />
                            </dl>

                            <div className="space-y-2">
                                <h3 className="text-sm font-semibold text-foreground">
                                    {t('page.pos_shifts.movements')}
                                </h3>
                                {shift.movements.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('page.pos_shifts.no_movements')}
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-border rounded-lg border border-border">
                                        {shift.movements.map((movement) => (
                                            <li
                                                key={movement.ulid}
                                                className="flex items-center justify-between gap-3 px-3 py-2 text-sm"
                                            >
                                                <div className="min-w-0">
                                                    <div className="font-medium text-foreground">
                                                        {t(
                                                            MOVEMENT_LABEL_KEYS[
                                                                movement
                                                                    .movement_type
                                                            ] ??
                                                                movement.movement_type,
                                                        )}
                                                    </div>
                                                    <div className="truncate text-xs text-muted-foreground">
                                                        {formatDateTime(
                                                            movement.created_at,
                                                        )}
                                                        {movement.reason
                                                            ? ` · ${movement.reason}`
                                                            : ''}
                                                    </div>
                                                </div>
                                                <div className="shrink-0 tabular-nums">
                                                    {formatCurrency(
                                                        movement.amount,
                                                    )}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            {shift.status === 'closing_review' &&
                                canApprove && (
                                    <div className="flex flex-col items-start gap-2 border-t border-border pt-4">
                                        {isOwnShift ? (
                                            <p className="text-sm text-muted-foreground">
                                                {t(
                                                    'page.pos_shifts.self_approval_forbidden',
                                                )}
                                            </p>
                                        ) : null}
                                        <Button
                                            type="button"
                                            disabled={
                                                !canApproveNow || isApproving
                                            }
                                            onClick={() => setConfirmOpen(true)}
                                        >
                                            {isApproving
                                                ? t('page.pos_shifts.approving')
                                                : t(
                                                      'page.pos_shifts.approve_variance',
                                                  )}
                                        </Button>
                                    </div>
                                )}
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            <AlertDialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.pos_shifts.approve_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.pos_shifts.approve_message')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('item_dialog.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={isApproving}
                            onClick={(event) => {
                                event.preventDefault();
                                setConfirmOpen(false);
                                onApprove(ulid);
                            }}
                        >
                            {t('page.pos_shifts.approve_confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

export default function PosShiftsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { user } = useAuth();
    const queryClient = useQueryClient();

    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters({
        initialFilters: { search: '', status: '', branch_id: '' },
    });

    const { data: response, isLoading } = useQuery<ListResponse>({
        queryKey: [QUERY_KEY, pagination, filters],
        queryFn: async () => {
            const { data } = await axios.get<ListResponse>(ENDPOINT, {
                params: {
                    page: pagination.page,
                    per_page: pagination.per_page,
                    ...filters,
                },
            });

            return data;
        },
    });

    const approve = useMutation({
        mutationFn: async (ulid: string) =>
            axios.post(`${ENDPOINT}/${ulid}/approve-variance`),
        onSuccess: (_response, ulid) => {
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            void queryClient.invalidateQueries({
                queryKey: ['pos-shift', ulid],
            });
            toast.success(t('page.pos_shifts.approved_success'));
        },
        onError: (error) => {
            toast.error(parseApiError(error).message);
        },
    });

    const columns = useMemo<ColumnDef<PosShift>[]>(
        () => [
            createTextColumn<PosShift>({
                accessorKey: 'shift_number',
                label: {
                    key: 'page.pos_shifts.shift_number',
                    fallback: 'Shift',
                },
                primary: true,
                mobile: 'title',
            }),
            {
                accessorKey: 'terminal_code',
                meta: { mobile: 'subtitle', mobileLabel: TERMINAL_LABEL },
                ...createSortingHeader(TERMINAL_LABEL),
                cell: ({ row }) => (
                    <div className="truncate">
                        {row.original.terminal_code ?? '-'} ·{' '}
                        {row.original.terminal_name ?? '-'}
                    </div>
                ),
            },
            {
                accessorKey: 'branch_name',
                meta: { mobile: 'detail', mobileLabel: BRANCH_LABEL },
                ...createSortingHeader(BRANCH_LABEL),
                cell: ({ row }) => <div>{row.original.branch_name ?? '-'}</div>,
            },
            {
                accessorKey: 'cashier_name',
                meta: { mobile: 'detail', mobileLabel: CASHIER_LABEL },
                ...createSortingHeader(CASHIER_LABEL),
                cell: ({ row }) => (
                    <div>{row.original.cashier_name ?? '-'}</div>
                ),
            },
            {
                accessorKey: 'status',
                meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
                ...createSortingHeader(STATUS_LABEL),
                cell: ({ row }) => (
                    <ShiftStatusBadge status={row.original.status} />
                ),
            },
            {
                accessorKey: 'expected_cash_amount',
                meta: {
                    numeric: true,
                    mobile: 'amount',
                    mobileLabel: EXPECTED_LABEL,
                },
                ...createSortingHeader(EXPECTED_LABEL, { align: 'right' }),
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatCurrency(row.original.expected_cash_amount)}
                    </div>
                ),
            },
            {
                accessorKey: 'cash_variance_amount',
                meta: {
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: VARIANCE_LABEL,
                },
                ...createSortingHeader(VARIANCE_LABEL, { align: 'right' }),
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatCurrency(row.original.cash_variance_amount)}
                    </div>
                ),
            },
            createActionsColumn<PosShift>(),
        ],
        [],
    );

    const filterFields = useMemo(
        () => [
            createTextFilterField(
                'search',
                { key: 'filter_field.search', fallback: 'Search' },
                {
                    key: 'page.pos_shifts.search_placeholder',
                    fallback: 'Search shift number...',
                },
            ),
            createSelectFilterField(
                'status',
                { key: 'page.pos_shifts.status', fallback: 'Status' },
                [
                    {
                        value: 'open',
                        label: {
                            key: 'page.pos_shifts.status_open',
                            fallback: 'Open',
                        },
                    },
                    {
                        value: 'closing_review',
                        label: {
                            key: 'page.pos_shifts.status_closing_review',
                            fallback: 'Closing Review',
                        },
                    },
                    {
                        value: 'closed',
                        label: {
                            key: 'page.pos_shifts.status_closed',
                            fallback: 'Closed',
                        },
                    },
                ],
                {
                    key: 'filter_field.all_statuses',
                    fallback: 'All statuses',
                },
            ),
            {
                name: 'branch_id',
                label: BRANCH_LABEL,
                component: (
                    <AsyncSelect
                        url="/api/branches"
                        placeholder={t('page.pos_terminals.select_branch')}
                    />
                ),
            },
        ],
        [t],
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('menu.pos_retail'), href: '#' },
        { title: t('menu.pos_shifts'), href: '/pos/shifts' },
    ];

    return (
        <>
            <Helmet>
                <title>{t('page.pos_shifts.title')}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('page.pos_shifts.title')}
                        description={t('page.pos_shifts.description')}
                    />

                    <DataTable<PosShift>
                        columns={columns}
                        data={response?.data ?? []}
                        pagination={{
                            page: response?.meta.current_page ?? 1,
                            per_page: response?.meta.per_page ?? 15,
                            total: response?.meta.total ?? 0,
                            last_page: response?.meta.last_page ?? 1,
                            from: response?.meta.from ?? 0,
                            to: response?.meta.to ?? 0,
                        }}
                        onPageChange={handlePageChange}
                        onPageSizeChange={handlePageSizeChange}
                        onSearchChange={handleSearchChange}
                        filterValue={String(filters.search ?? '')}
                        filters={filters}
                        onFilterChange={handleFilterChange}
                        onResetFilters={resetFilters}
                        filterFields={filterFields}
                        isLoading={isLoading}
                        entityName={t('page.pos_shifts.title')}
                        searchPlaceholder={t(
                            'page.pos_shifts.search_placeholder',
                        )}
                        onView={(shift) => setSelectedUlid(shift.ulid)}
                    />
                </div>
            </AppLayout>

            {selectedUlid !== null && (
                <ShiftDetailDialog
                    ulid={selectedUlid}
                    canApprove={can('pos.shift.approve_variance')}
                    currentUserId={user?.id ?? null}
                    isApproving={approve.isPending}
                    onClose={() => setSelectedUlid(null)}
                    onApprove={(ulid) => approve.mutate(ulid)}
                />
            )}
        </>
    );
}
