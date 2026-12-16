'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { paginationProps, useListTable } from '@/components/common/list-table';
import {
    type Paginated,
    paginatorMeta,
    type ShiftSwapRequest,
    type SwapStatus,
} from '@/components/shift-scheduling/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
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
import {
    createActionsColumn,
    createDateColumn,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

type Decision = 'approve' | 'reject';

const STATUSES: SwapStatus[] = ['pending', 'approved', 'rejected', 'cancelled'];

const STATUS_VARIANT: Record<
    SwapStatus,
    'warning' | 'success' | 'destructive-soft' | 'outline'
> = {
    pending: 'warning',
    approved: 'success',
    rejected: 'destructive-soft',
    cancelled: 'outline',
};

export default function ShiftSwapsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const table = useListTable(25);

    const [statusFilter, setStatusFilter] = useState<string>('');
    const [deciding, setDeciding] = useState<{
        swap: ShiftSwapRequest;
        decision: Decision;
    } | null>(null);

    const canView = can('shift_schedule');
    const canDecide = can('shift_schedule.swap.edit');

    const listQuery = useQuery({
        queryKey: ['shift-swaps', table.page, table.perPage, statusFilter],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<ShiftSwapRequest>>(
                '/api/shift-swap-requests',
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        status: statusFilter === '' ? undefined : statusFilter,
                    },
                },
            );

            return data;
        },
        enabled: canView,
    });

    const decideMutation = useMutation({
        mutationFn: async ({
            swap,
            decision,
        }: {
            swap: ShiftSwapRequest;
            decision: Decision;
        }) => {
            await axios.post(
                `/api/shift-swap-requests/${swap.ulid}/${decision}`,
            );

            return decision;
        },
        onSuccess: (decision) => {
            toast.success(
                t('shift_scheduling.swaps.decided', {
                    decision: t(
                        decision === 'approve'
                            ? 'shift_scheduling.swaps.status.approved'
                            : 'shift_scheduling.swaps.status.rejected',
                    ).toLowerCase(),
                }),
            );
            setDeciding(null);
            void queryClient.invalidateQueries({ queryKey: ['shift-swaps'] });
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const columns = useMemo<ColumnDef<ShiftSwapRequest>[]>(
        () => [
            createDateColumn<ShiftSwapRequest>({
                accessorKey: 'work_date',
                label: t('shift_scheduling.swaps.column.work_date'),
                mobile: 'detail',
            }),
            {
                id: 'requester',
                header: t('shift_scheduling.swaps.column.requester'),
                meta: {
                    headerLabel: t('shift_scheduling.swaps.column.requester'),
                    mobile: 'title',
                    mobileLabel: t('shift_scheduling.swaps.column.requester'),
                },
                cell: ({ row }) =>
                    row.original.requester?.name ??
                    `#${row.original.requester_employee_id}`,
            },
            {
                id: 'target',
                header: t('shift_scheduling.swaps.column.target'),
                meta: {
                    headerLabel: t('shift_scheduling.swaps.column.target'),
                    mobile: 'subtitle',
                    mobileLabel: t('shift_scheduling.swaps.column.target'),
                },
                cell: ({ row }) =>
                    row.original.target?.name ??
                    `#${row.original.target_employee_id}`,
            },
            createTextColumn<ShiftSwapRequest>({
                accessorKey: 'reason',
                label: t('shift_scheduling.swaps.column.reason'),
                mobile: 'detail',
            }),
            {
                id: 'status',
                header: t('shift_scheduling.swaps.column.status'),
                meta: {
                    headerLabel: t('shift_scheduling.swaps.column.status'),
                    mobile: 'badge',
                    mobileLabel: t('shift_scheduling.swaps.column.status'),
                },
                cell: ({ row }) => (
                    <Badge variant={STATUS_VARIANT[row.original.status]}>
                        {t(
                            `shift_scheduling.swaps.status.${row.original.status}`,
                        )}
                    </Badge>
                ),
            },
            createActionsColumn<ShiftSwapRequest>(),
        ],
        [t],
    );

    const getExtraActionItems = useCallback(
        (swap: ShiftSwapRequest) => {
            if (swap.status !== 'pending' || !canDecide) {
                return [];
            }

            return (['reject', 'approve'] as const).map((decision) => (
                <DropdownMenuItem
                    key={decision}
                    className={
                        decision === 'reject'
                            ? 'text-destructive-foreground focus:text-destructive-foreground'
                            : undefined
                    }
                    onClick={() => setDeciding({ swap, decision })}
                >
                    {t(
                        decision === 'approve'
                            ? 'shift_scheduling.swaps.approve'
                            : 'shift_scheduling.swaps.reject',
                    )}
                </DropdownMenuItem>
            ));
        },
        [canDecide, t],
    );

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling.swaps.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling.common.no_permission')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const rows = listQuery.data?.data ?? [];
    const meta = paginatorMeta(listQuery.data);

    return (
        <AppLayout>
            <Helmet>
                <title>{t('shift_scheduling.swaps.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling.swaps.title')}
                    description={t('shift_scheduling.swaps.description')}
                />

                <p className="text-sm text-muted-foreground">
                    {t('shift_scheduling.common.sod_note')}
                </p>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <Select
                        value={statusFilter === '' ? 'all' : statusFilter}
                        onValueChange={(value) => {
                            setStatusFilter(value === 'all' ? '' : value);
                            table.setPage(1);
                        }}
                    >
                        <SelectTrigger className="sm:w-56">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('shift_scheduling.swaps.filter.all')}
                            </SelectItem>
                            {STATUSES.map((status) => (
                                <SelectItem key={status} value={status}>
                                    {t(
                                        `shift_scheduling.swaps.status.${status}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {listQuery.isError && (
                    <PageBanner
                        tone="destructive"
                        title={t('shift_scheduling.common.error')}
                        action={
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                onClick={() => void listQuery.refetch()}
                            >
                                {t('shift_scheduling.common.retry')}
                            </Button>
                        }
                    />
                )}

                <DataTable<ShiftSwapRequest>
                    columns={columns}
                    data={rows}
                    pagination={paginationProps(meta)}
                    onPageChange={table.setPage}
                    onPageSizeChange={table.onPageSizeChange}
                    onSearchChange={table.onSearchChange}
                    filterValue={table.search}
                    filters={{}}
                    onFilterChange={() => undefined}
                    onResetFilters={() => {
                        table.resetSearch();
                        setStatusFilter('');
                    }}
                    isLoading={listQuery.isLoading}
                    searchPlaceholder={t('shift_scheduling.common.search')}
                    entityName={t('shift_scheduling.swaps.title')}
                    getExtraActionItems={getExtraActionItems}
                />

                {!listQuery.isLoading &&
                    !listQuery.isError &&
                    rows.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling.swaps.empty')}
                        </p>
                    )}
            </div>

            <Dialog
                open={deciding !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeciding(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {deciding?.decision === 'approve'
                                ? t('shift_scheduling.swaps.approve')
                                : t('shift_scheduling.swaps.reject')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('shift_scheduling.common.sod_note')}
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeciding(null)}
                            disabled={decideMutation.isPending}
                        >
                            {t('shift_scheduling.common.cancel')}
                        </Button>
                        <Button
                            type="button"
                            disabled={
                                !canDecide ||
                                decideMutation.isPending ||
                                deciding === null
                            }
                            onClick={() => {
                                if (deciding !== null) {
                                    decideMutation.mutate(deciding);
                                }
                            }}
                        >
                            {deciding?.decision === 'approve'
                                ? t('shift_scheduling.swaps.approve')
                                : t('shift_scheduling.swaps.reject')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
