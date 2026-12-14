'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { DataTable } from '@/components/common/DataTableCore';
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
                t('shift_scheduling_ui.swaps.decided', {
                    decision: t(
                        decision === 'approve'
                            ? 'shift_scheduling_ui.swaps.status.approved'
                            : 'shift_scheduling_ui.swaps.status.rejected',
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
            createTextColumn<ShiftSwapRequest>({
                accessorKey: 'work_date',
                label: t('shift_scheduling_ui.swaps.column.work_date'),
                primary: true,
            }),
            {
                id: 'requester',
                header: t('shift_scheduling_ui.swaps.column.requester'),
                meta: {
                    headerLabel: t(
                        'shift_scheduling_ui.swaps.column.requester',
                    ),
                },
                cell: ({ row }) =>
                    row.original.requester?.name ??
                    `#${row.original.requester_employee_id}`,
            },
            {
                id: 'target',
                header: t('shift_scheduling_ui.swaps.column.target'),
                meta: {
                    headerLabel: t('shift_scheduling_ui.swaps.column.target'),
                },
                cell: ({ row }) =>
                    row.original.target?.name ??
                    `#${row.original.target_employee_id}`,
            },
            createTextColumn<ShiftSwapRequest>({
                accessorKey: 'reason',
                label: t('shift_scheduling_ui.swaps.column.reason'),
            }),
            {
                id: 'status',
                header: t('shift_scheduling_ui.swaps.column.status'),
                meta: {
                    headerLabel: t('shift_scheduling_ui.swaps.column.status'),
                },
                cell: ({ row }) => (
                    <Badge variant={STATUS_VARIANT[row.original.status]}>
                        {t(
                            `shift_scheduling_ui.swaps.status.${row.original.status}`,
                        )}
                    </Badge>
                ),
            },
            {
                id: 'actions',
                header: '',
                meta: { headerLabel: '' },
                cell: ({ row }) => {
                    const swap = row.original;

                    if (swap.status !== 'pending' || !canDecide) {
                        return null;
                    }

                    return (
                        <div className="flex justify-end gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setDeciding({ swap, decision: 'reject' })
                                }
                            >
                                {t('shift_scheduling_ui.swaps.reject')}
                            </Button>
                            <Button
                                size="sm"
                                onClick={() =>
                                    setDeciding({ swap, decision: 'approve' })
                                }
                            >
                                {t('shift_scheduling_ui.swaps.approve')}
                            </Button>
                        </div>
                    );
                },
            },
        ],
        [t, canDecide],
    );

    if (!canView) {
        return (
            <AppLayout>
                <Helmet>
                    <title>{t('shift_scheduling_ui.swaps.title')}</title>
                </Helmet>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('shift_scheduling_ui.common.no_permission')}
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
                <title>{t('shift_scheduling_ui.swaps.title')}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('shift_scheduling_ui.swaps.title')}
                    description={t('shift_scheduling_ui.swaps.description')}
                />

                <p className="text-sm text-muted-foreground">
                    {t('shift_scheduling_ui.common.sod_note')}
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
                                {t('shift_scheduling_ui.swaps.filter.all')}
                            </SelectItem>
                            {STATUSES.map((status) => (
                                <SelectItem key={status} value={status}>
                                    {t(
                                        `shift_scheduling_ui.swaps.status.${status}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {listQuery.isError && (
                    <div
                        role="alert"
                        className="flex items-center justify-between rounded-md border border-destructive/30 bg-destructive-soft p-3 text-sm"
                    >
                        <span>{t('shift_scheduling_ui.common.error')}</span>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => void listQuery.refetch()}
                        >
                            {t('shift_scheduling_ui.common.retry')}
                        </Button>
                    </div>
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
                    searchPlaceholder={t('shift_scheduling_ui.common.search')}
                    entityName={t('shift_scheduling_ui.swaps.title')}
                />

                {!listQuery.isLoading &&
                    !listQuery.isError &&
                    rows.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            {t('shift_scheduling_ui.swaps.empty')}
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
                                ? t('shift_scheduling_ui.swaps.approve')
                                : t('shift_scheduling_ui.swaps.reject')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('shift_scheduling_ui.common.sod_note')}
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeciding(null)}
                            disabled={decideMutation.isPending}
                        >
                            {t('shift_scheduling_ui.common.cancel')}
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
                                ? t('shift_scheduling_ui.swaps.approve')
                                : t('shift_scheduling_ui.swaps.reject')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
