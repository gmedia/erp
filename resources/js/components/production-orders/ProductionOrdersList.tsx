'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createAsyncSelectFilterField,
    createBranchFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { parseApiError } from '@/utils/errorHandling';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import {
    createProductionOrderColumns,
    type ProductionOrderPermissions,
} from './ProductionOrderColumns';
import { ProductionOrderCompleteDialog } from './ProductionOrderCompleteDialog';
import { ProductionOrderConfirmDialog } from './ProductionOrderConfirmDialog';
import { ProductionOrderDetailDialog } from './ProductionOrderDetailDialog';
import { ProductionOrderFormDialog } from './ProductionOrderFormDialog';
import { ProductionOrderIssueDialog } from './ProductionOrderIssueDialog';
import { ProductionOrderReverseDialog } from './ProductionOrderReverseDialog';
import {
    PRODUCTION_ORDER_API_ENDPOINT,
    PRODUCTION_ORDER_QUERY_KEY,
    PRODUCTION_ORDER_STATUSES,
    productionOrderPath,
} from './production-order-helpers';
import { useProductionOrderActions } from './useProductionOrderActions';

type PostDialog = 'issue' | 'complete' | 'reverse';

/** Detail order aktif: `initialData` dari baris daftar bila ada, lalu disegarkan (dan di-invalidate oleh setiap aksi). */
function useProductionOrderDetail(
    ulid: string | null,
    rows: readonly ProductionOrderItem[],
) {
    const query = useQuery<ProductionOrderItem>({
        queryKey: [...PRODUCTION_ORDER_QUERY_KEY, 'detail', ulid],
        enabled: ulid !== null,
        initialData: () => rows.find((row) => row.ulid === ulid),
        queryFn: async () => {
            const response = await axiosInstance.get(
                productionOrderPath({ ulid: ulid as string }),
            );

            return response.data.data as ProductionOrderItem;
        },
    });

    return {
        order: ulid === null ? null : (query.data ?? null),
        error:
            ulid !== null && query.isError && !query.data
                ? parseApiError(query.error).message
                : null,
    };
}

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.production_orders.search_placeholder',
                fallback: 'Search order number or product...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'page.production_orders.column.status', fallback: 'Status' },
            PRODUCTION_ORDER_STATUSES.map((status) => ({
                value: status,
                label: {
                    key: `page.production_orders.status.${status}`,
                    fallback: status,
                },
            })),
            {
                key: 'page.production_orders.all_statuses',
                fallback: 'All statuses',
            },
        ),
        createAsyncSelectFilterField(
            'product_id',
            {
                key: 'page.production_orders.column.product',
                fallback: 'Finished Product',
            },
            '/api/products',
            {
                key: 'page.production_orders.all_products',
                fallback: 'All products',
            },
        ),
        createBranchFilterField(),
    ];
}

export function ProductionOrdersList() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const permissions = useMemo<ProductionOrderPermissions>(
        () => ({
            canCreate: can('production_order.create'),
            canEdit: can('production_order.edit'),
            canDelete: can('production_order.delete'),
        }),
        [can],
    );
    const workflow = useMemo(
        () => ({
            canEdit: permissions.canEdit,
            canRelease: can('production_order.release'),
            canConsume: can('production_order.consume'),
            canComplete: can('production_order.complete'),
            canReverse: can('production_order.reverse'),
        }),
        [can, permissions.canEdit],
    );

    const crud = useCrudPage<ProductionOrderItem, unknown>({
        entityName: 'Production Order',
        toastEntityName: t('page.production_orders.entity_name'),
        apiEndpoint: PRODUCTION_ORDER_API_ENDPOINT,
        queryKey: PRODUCTION_ORDER_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            status: '',
            product_id: '',
            branch_id: '',
        },
        initialPagination: { page: 1, per_page: 15 },
    });

    const actions = useProductionOrderActions();
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<ProductionOrderItem | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [postDialog, setPostDialog] = useState<{
        kind: PostDialog;
        ulid: string;
    } | null>(null);

    // Order aktif diambil lewat query detail sendiri (diisi awal dari baris daftar) sehingga dialog tetap
    // terbuka dan segar setelah aksi walau filter status aktif membuat barisnya hilang dari daftar.
    const detail = useProductionOrderDetail(detailUlid, crud.data);
    const post = useProductionOrderDetail(postDialog?.ulid ?? null, crud.data);
    const detailOrder = detail.order;
    const postOrder = post.order;

    const columns = useMemo(
        () =>
            createProductionOrderColumns({
                ...permissions,
                onView: (order) => setDetailUlid(order.ulid),
                onEdit: (order) => {
                    setEditing(order);
                    setFormOpen(true);
                },
                onDelete: crud.handleDelete,
            }),
        [permissions, crud.handleDelete],
    );
    const filterFields = useMemo(() => createFilterFields(), []);
    const openPost = (kind: PostDialog) => (order: ProductionOrderItem) =>
        setPostDialog({ kind, ulid: order.ulid });
    const closePost = (next: boolean) => {
        if (!next) setPostDialog(null);
    };

    return (
        <>
            <DataTable<ProductionOrderItem>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={(next) =>
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName={t('page.production_orders.entity_name')}
                searchPlaceholder={t(
                    'page.production_orders.search_placeholder',
                )}
                onAdd={
                    permissions.canCreate
                        ? () => {
                              setEditing(null);
                              setFormOpen(true);
                          }
                        : undefined
                }
            />

            <ProductionOrderFormDialog
                open={formOpen}
                entity={editing}
                onOpenChange={(next) => {
                    setFormOpen(next);
                    if (!next) setEditing(null);
                }}
            />

            <ProductionOrderDetailDialog
                open={detailUlid !== null}
                order={detailOrder}
                error={detail.error}
                permissions={workflow}
                onClose={() => setDetailUlid(null)}
                onConfirm={actions.request}
                onIssue={openPost('issue')}
                onComplete={openPost('complete')}
                onReverse={openPost('reverse')}
            />

            {postOrder && postDialog?.kind === 'issue' ? (
                <ProductionOrderIssueDialog
                    open
                    order={postOrder}
                    onOpenChange={closePost}
                />
            ) : null}
            {postOrder && postDialog?.kind === 'complete' ? (
                <ProductionOrderCompleteDialog
                    open
                    order={postOrder}
                    onOpenChange={closePost}
                />
            ) : null}
            {postOrder && postDialog?.kind === 'reverse' ? (
                <ProductionOrderReverseDialog
                    open
                    order={postOrder}
                    onOpenChange={closePost}
                />
            ) : null}

            <ProductionOrderConfirmDialog actions={actions} />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && permissions.canDelete}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) =>
                    `${item.order_number} - ${item.product.name}`
                }
                title={t('page.production_orders.delete_title')}
            />
        </>
    );
}
