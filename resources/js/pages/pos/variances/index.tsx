'use client';

import { useMutation, useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import {
    POS_BRANCH_FILTER_FIELD,
    PosBackofficeTableSection,
    usePosBackofficeList,
    type PosBackofficeListResponse,
} from '@/components/pos/PosBackofficeTableSection';
import {
    PosPendingProofsBadge,
    PosStockVarianceStatusBadge,
    PosTaxStatusBadge,
    ReconcileStockVarianceDialog,
    type PosStockVariance,
    type ReconcileStockVariancePayload,
} from '@/components/pos/ReconcileStockVarianceDialog';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type { BreadcrumbItem } from '@/types';
import { createActionsColumn, createSortingHeader } from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';
import {
    formatCurrency,
    formatDateTime,
    formatNumber,
} from '@/utils/formatters';

const ENDPOINT = '/api/pos/stock-variances';
const QUERY_KEY = ['pos-stock-variances'];
const DEFAULT_COLUMN_VISIBILITY: Record<string, boolean> = {
    warehouse_name: false,
    branch_name: false,
    pos_order_pending_payment_proofs_count: false,
    pos_order_stock_reconciliation_status: false,
    created_at: false,
};

const ORDER_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.order_number',
    fallback: 'Order',
};
const PRODUCT_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.product',
    fallback: 'Product',
};
const WAREHOUSE_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.warehouse',
    fallback: 'Warehouse',
};
const BRANCH_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.branch',
    fallback: 'Branch',
};
const SHORTAGE_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.shortage_quantity',
    fallback: 'Shortage',
};
const PROVISIONAL_COGS_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.provisional_cogs_amount',
    fallback: 'Provisional COGS',
};
const RECONCILIATION_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.stock_reconciliation_status',
    fallback: 'Stock reconciliation',
};
const TAX_STATUS_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.tax_status',
    fallback: 'Tax status',
};
const PENDING_PROOFS_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.pending_payment_proofs',
    fallback: 'Pending proofs',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.status',
    fallback: 'Status',
};
const CREATED_LABEL: TranslatableLabel = {
    key: 'page.pos_variances.created_at',
    fallback: 'Created',
};

const STATUS_FILTER_OPTIONS = [
    'pending_review',
    'resolved_via_receipt',
    'resolved_via_transfer',
    'resolved_via_inbound_adjustment',
    'resolved_via_stocktake',
] as const;

export default function PosStockVariancesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [reconciling, setReconciling] = useState<PosStockVariance | null>(
        null,
    );

    const canView = can('pos.stock_variance.view');
    const canReconcile = can('pos.stock_variance.reconcile');
    const canViewAllBranches = can('view_all_branches');

    const list = usePosBackofficeList<PosStockVariance>({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        initialFilters: { search: '', status: '', branch_id: '' },
        enabled: canView,
    });

    const pendingQuery = useQuery<PosBackofficeListResponse<PosStockVariance>>({
        queryKey: [...QUERY_KEY, 'pending-summary'],
        queryFn: async () => {
            const { data } = await axios.get<
                PosBackofficeListResponse<PosStockVariance>
            >(ENDPOINT, {
                params: { status: 'pending_review', per_page: 1 },
            });

            return data;
        },
        enabled: canView,
    });

    const pendingCount = pendingQuery.data?.meta.total ?? 0;

    const reconcile = useMutation({
        mutationFn: async ({
            variance,
            payload,
        }: {
            variance: PosStockVariance;
            payload: ReconcileStockVariancePayload;
        }) => axios.post(`${ENDPOINT}/${variance.ulid}/reconcile`, payload),
        onSuccess: () => {
            list.invalidate();
            toast.success(t('page.pos_variances.reconcile_success'));
            setReconciling(null);
        },
        onError: (error) => {
            toast.error(parseApiError(error).message);
        },
    });

    const columns = useMemo<ColumnDef<PosStockVariance>[]>(
        () => [
            {
                accessorKey: 'pos_order.order_number',
                meta: { mobile: 'title', mobileLabel: ORDER_LABEL },
                ...createSortingHeader(ORDER_LABEL),
                cell: ({ row }) => (
                    <div className="font-medium text-foreground">
                        {row.original.pos_order?.order_number ?? '-'}
                    </div>
                ),
            },
            {
                accessorKey: 'product.name',
                meta: {
                    mobile: 'subtitle',
                    mobileLabel: PRODUCT_LABEL,
                },
                ...createSortingHeader(PRODUCT_LABEL),
                cell: ({ row }) => {
                    const product =
                        row.original.product === null
                            ? '-'
                            : `${row.original.product.code ?? '-'} · ${row.original.product.name}`;

                    return (
                        <div className="max-w-40 truncate" title={product}>
                            {product}
                        </div>
                    );
                },
            },
            {
                accessorKey: 'warehouse.name',
                meta: { mobile: 'detail', mobileLabel: WAREHOUSE_LABEL },
                ...createSortingHeader(WAREHOUSE_LABEL),
                cell: ({ row }) => (
                    <div>{row.original.warehouse?.name ?? '-'}</div>
                ),
            },
            {
                accessorKey: 'branch.name',
                meta: { mobile: 'detail', mobileLabel: BRANCH_LABEL },
                ...createSortingHeader(BRANCH_LABEL),
                cell: ({ row }) => (
                    <div>{row.original.branch?.name ?? '-'}</div>
                ),
            },
            {
                accessorKey: 'shortage_quantity',
                meta: {
                    numeric: true,
                    mobile: 'amount',
                    mobileLabel: SHORTAGE_LABEL,
                },
                ...createSortingHeader(SHORTAGE_LABEL, { align: 'right' }),
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatNumber(row.original.shortage_quantity, {
                            minimumFractionDigits: 2,
                            maximumFractionDigits: 2,
                        })}
                    </div>
                ),
            },
            {
                accessorKey: 'provisional_cogs_amount',
                meta: {
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: PROVISIONAL_COGS_LABEL,
                },
                ...createSortingHeader(PROVISIONAL_COGS_LABEL, {
                    align: 'right',
                }),
                cell: ({ row }) => (
                    <div className="text-right whitespace-nowrap tabular-nums">
                        {formatCurrency(row.original.provisional_cogs_amount)}
                    </div>
                ),
            },
            {
                accessorKey: 'pos_order.tax_status',
                meta: { mobile: 'detail', mobileLabel: TAX_STATUS_LABEL },
                ...createSortingHeader(TAX_STATUS_LABEL),
                cell: ({ row }) => (
                    <PosTaxStatusBadge
                        status={row.original.pos_order?.tax_status ?? null}
                    />
                ),
            },
            {
                accessorKey: 'pos_order.pending_payment_proofs_count',
                meta: { mobile: 'detail', mobileLabel: PENDING_PROOFS_LABEL },
                ...createSortingHeader(PENDING_PROOFS_LABEL),
                cell: ({ row }) => (
                    <PosPendingProofsBadge
                        count={
                            row.original.pos_order
                                ?.pending_payment_proofs_count ?? 0
                        }
                    />
                ),
            },
            {
                accessorKey: 'pos_order.stock_reconciliation_status',
                meta: {
                    mobile: 'detail',
                    mobileLabel: RECONCILIATION_LABEL,
                },
                ...createSortingHeader(RECONCILIATION_LABEL),
                cell: ({ row }) => {
                    const status =
                        row.original.pos_order?.stock_reconciliation_status;

                    return (
                        <Badge
                            variant={
                                status === 'reconciled' ? 'success' : 'warning'
                            }
                        >
                            {t(
                                `page.pos_variances.reconciliation_${status ?? 'shortage_pending'}`,
                            )}
                        </Badge>
                    );
                },
            },
            {
                accessorKey: 'status',
                meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
                ...createSortingHeader(STATUS_LABEL),
                cell: ({ row }) => (
                    <PosStockVarianceStatusBadge status={row.original.status} />
                ),
            },
            {
                accessorKey: 'created_at',
                meta: { mobile: 'detail', mobileLabel: CREATED_LABEL },
                ...createSortingHeader(CREATED_LABEL),
                cell: ({ row }) => (
                    <div className="whitespace-nowrap">
                        {formatDateTime(row.original.created_at, {
                            fallback: '-',
                        })}
                    </div>
                ),
            },
            createActionsColumn<PosStockVariance>(),
        ],
        [t],
    );

    const filterFields = useMemo(() => {
        const fields = [
            createTextFilterField(
                'search',
                { key: 'filter_field.search', fallback: 'Search' },
                {
                    key: 'page.pos_variances.search_placeholder',
                    fallback: 'Search order number, product code, or name...',
                },
            ),
            createSelectFilterField(
                'status',
                STATUS_LABEL,
                STATUS_FILTER_OPTIONS.map((status) => ({
                    value: status,
                    label: {
                        key: `page.pos_variances.status_${status}`,
                        fallback: status,
                    },
                })),
                {
                    key: 'filter_field.all_statuses',
                    fallback: 'All statuses',
                },
            ),
        ];

        if (canViewAllBranches) {
            fields.push(POS_BRANCH_FILTER_FIELD);
        }

        return fields;
    }, [canViewAllBranches]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('menu.pos_retail'), href: '#' },
        { title: t('menu.pos_variances'), href: '/pos/variances' },
    ];

    if (!canView) {
        return null;
    }

    return (
        <>
            <Helmet>
                <title>{t('page.pos_variances.title')}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <PosBackofficeTableSection<PosStockVariance>
                    title={t('page.pos_variances.title')}
                    description={`${t('page.pos_variances.description')} ${t(
                        'page.pos_variances.pending_summary',
                        { count: String(pendingCount) },
                    )}`}
                    columns={columns}
                    list={list}
                    filterFields={filterFields}
                    entityName={t('page.pos_variances.title')}
                    searchPlaceholder={t(
                        'page.pos_variances.search_placeholder',
                    )}
                    defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                    getExtraActionItems={(variance) =>
                        canReconcile && variance.status === 'pending_review'
                            ? [
                                  <DropdownMenuItem
                                      key="reconcile"
                                      onClick={() => setReconciling(variance)}
                                  >
                                      {t('page.pos_variances.reconcile_action')}
                                  </DropdownMenuItem>,
                              ]
                            : []
                    }
                />
            </AppLayout>

            {reconciling !== null && (
                <ReconcileStockVarianceDialog
                    key={reconciling.ulid}
                    variance={reconciling}
                    canOverrideExpiredLot={can('product_lot.override_expired')}
                    isSubmitting={reconcile.isPending}
                    onClose={() => setReconciling(null)}
                    onSubmit={(payload) =>
                        reconcile.mutate({ variance: reconciling, payload })
                    }
                />
            )}
        </>
    );
}
