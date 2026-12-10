'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import type { PosShift } from '@/components/pos/pos-types';
import {
    POS_BRANCH_FILTER_FIELD,
    PosBackofficeTableSection,
    usePosBackofficeList,
} from '@/components/pos/PosBackofficeTableSection';
import {
    ShiftDetailDialog,
    ShiftStatusBadge,
} from '@/components/pos/ShiftDetailDialog';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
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
import { formatCurrency } from '@/utils/formatters';

const ENDPOINT = '/api/pos/shifts';
const QUERY_KEY = ['pos-shifts'];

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

export default function PosShiftsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { user } = useAuth();
    const queryClient = useQueryClient();

    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);

    const canView = can('pos.shift.view');

    const list = usePosBackofficeList<PosShift>({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        initialFilters: { search: '', status: '', branch_id: '' },
        enabled: canView,
    });

    const approve = useMutation({
        mutationFn: async (ulid: string) =>
            axios.post(`${ENDPOINT}/${ulid}/approve-variance`),
        onSuccess: (_response, ulid) => {
            list.invalidate();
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
            POS_BRANCH_FILTER_FIELD,
        ],
        [],
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('menu.pos_retail'), href: '#' },
        { title: t('menu.pos_shifts'), href: '/pos/shifts' },
    ];

    if (!canView) {
        return null;
    }

    return (
        <>
            <Helmet>
                <title>{t('page.pos_shifts.title')}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <PosBackofficeTableSection<PosShift>
                    title={t('page.pos_shifts.title')}
                    description={t('page.pos_shifts.description')}
                    columns={columns}
                    list={list}
                    filterFields={filterFields}
                    entityName={t('page.pos_shifts.title')}
                    searchPlaceholder={t('page.pos_shifts.search_placeholder')}
                    onView={(shift) => setSelectedUlid(shift.ulid)}
                />
            </AppLayout>

            {selectedUlid !== null && (
                <ShiftDetailDialog
                    key={selectedUlid ?? 'closed'}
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
