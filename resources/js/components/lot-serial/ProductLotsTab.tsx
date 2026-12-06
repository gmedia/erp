'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createProductFilterField,
    createSelectFilterField,
    createTextFilterField,
    createWarehouseFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ProductLotFormData } from '@/utils/schemas';
import { useMemo, useState } from 'react';
import { BarcodeLookupDialog } from './BarcodeLookupDialog';
import { createProductLotColumns, type ProductLot } from './ProductLotColumns';
import { ProductLotFormDialog } from './ProductLotFormDialog';
import { TraceSummary } from './TraceSummary';
import { TraceabilityTimelineDialog } from './TraceabilityTimelineDialog';
import { LOT_STATUSES } from './lot-serial-helpers';

const API_ENDPOINT = '/api/product-lots';
const QUERY_KEY = ['product-lots'];
const DEFAULT_COLUMN_VISIBILITY = { warehouse: false };
const LOT_STATUS_OPTIONS = LOT_STATUSES.map((value) => ({
    value,
    label: { key: `page.product_lots.status_${value}`, fallback: value },
}));

interface ProductLotsTabProps {
    barcodeOpen: boolean;
    onBarcodeOpenChange: (open: boolean) => void;
}

export function ProductLotsTab({
    barcodeOpen,
    onBarcodeOpenChange,
}: Readonly<ProductLotsTabProps>) {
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

    const filterFields = useMemo<FieldDescriptor[]>(
        () => [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                {
                    key: 'page.product_lots.search_placeholder',
                    fallback: 'Search lot, product, or warehouse...',
                },
            ),
            createProductFilterField(),
            createWarehouseFilterField(),
            createSelectFilterField(
                'status',
                { key: 'column.status', fallback: 'Status' },
                LOT_STATUS_OPTIONS,
                { key: 'filter.all_statuses', fallback: 'All statuses' },
            ),
        ],
        [],
    );

    return (
        <>
            <DataTable<ProductLot>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={
                    crud.filters as Record<string, string | number | undefined>
                }
                onFilterChange={(next) =>
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                exportEndpoint=""
                entityName="Product Lot"
                onAdd={canCreate ? crud.handleAdd : undefined}
            />
            <ProductLotFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />
            <TraceabilityTimelineDialog
                open={traceTarget !== null}
                onClose={() => setTraceTarget(null)}
                title={traceTarget?.lot_number ?? ''}
                endpoint={
                    traceTarget
                        ? `${API_ENDPOINT}/${traceTarget.ulid}/trace`
                        : null
                }
                queryKey={['product-lot-trace', traceTarget?.ulid ?? '']}
                renderSummary={() =>
                    traceTarget ? (
                        <TraceSummary
                            kind="lot"
                            productName={traceTarget.product?.name}
                            status={traceTarget.status}
                        />
                    ) : null
                }
            />
            <BarcodeLookupDialog
                open={barcodeOpen}
                onClose={() => onBarcodeOpenChange(false)}
            />
        </>
    );
}
