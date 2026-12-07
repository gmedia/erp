'use client';

import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ProductLotFormData } from '@/utils/schemas';
import { useMemo, useState } from 'react';
import { LotSerialDataTable } from './LotSerialDataTable';
import { createProductLotColumns, type ProductLot } from './ProductLotColumns';
import { ProductLotFormDialog } from './ProductLotFormDialog';
import { createLotSerialFilterFields } from './lot-serial-filters';
import { LOT_STATUSES } from './lot-serial-helpers';

const API_ENDPOINT = '/api/product-lots';
const QUERY_KEY = ['product-lots'];
const DEFAULT_COLUMN_VISIBILITY = { warehouse: false };
const LOT_STATUS_OPTIONS = LOT_STATUSES.map((value) => ({
    value,
    label: { key: `page.product_lots.status_${value}`, fallback: value },
}));

export function ProductLotsTab() {
    const { can } = usePermissions();
    const canCreate = can('product_lot.create');
    const canEdit = can('product_lot.edit');

    const crud = useCrudPage<ProductLot, ProductLotFormData>({
        entityName: 'Product Lot',
        apiEndpoint: API_ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            product_id: '',
            warehouse_id: '',
            status: '',
        },
        loadDetailOnEdit: false,
    });

    const [traceTarget, setTraceTarget] = useState<ProductLot | null>(null);

    const columns = useMemo(
        () =>
            createProductLotColumns({
                canEdit,
                onEdit: crud.handleEdit,
                onTrace: setTraceTarget,
            }),
        [canEdit, crud.handleEdit],
    );

    const filterFields = useMemo(
        () =>
            createLotSerialFilterFields(
                {
                    key: 'page.product_lots.search_placeholder',
                    fallback: 'Search lot, product, or warehouse...',
                },
                LOT_STATUS_OPTIONS,
            ),
        [],
    );

    return (
        <LotSerialDataTable<ProductLot>
            kind="lot"
            entityName="Product Lot"
            columns={columns}
            crud={crud}
            filterFields={filterFields}
            defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
            apiEndpoint={API_ENDPOINT}
            queryKeyPrefix="product-lot-trace"
            traceTarget={traceTarget}
            onTraceTargetChange={setTraceTarget}
            traceTitle={(item) => item.lot_number}
            onAdd={canCreate ? crud.handleAdd : undefined}
            form={
                <ProductLotFormDialog
                    open={crud.isFormOpen}
                    onOpenChange={crud.handleFormClose}
                    entity={crud.selectedItem}
                    onSubmit={crud.handleFormSubmit}
                    isLoading={crud.isCreating || crud.isUpdating}
                />
            }
        />
    );
}
