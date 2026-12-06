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
import { type ProductSerialFormData } from '@/utils/schemas';
import { useMemo, useState } from 'react';
import { BarcodeLookupDialog } from './BarcodeLookupDialog';
import {
    createProductSerialColumns,
    type ProductSerial,
} from './ProductSerialColumns';
import { ProductSerialFormDialog } from './ProductSerialFormDialog';
import { TraceSummary } from './TraceSummary';
import { TraceabilityTimelineDialog } from './TraceabilityTimelineDialog';
import { SERIAL_STATUSES } from './lot-serial-helpers';

const API_ENDPOINT = '/api/product-serials';
const QUERY_KEY = ['product-serials'];
const DEFAULT_COLUMN_VISIBILITY = { warehouse: false, lot: false };
const SERIAL_STATUS_OPTIONS = SERIAL_STATUSES.map((value) => ({
    value,
    label: { key: `page.product_serials.status_${value}`, fallback: value },
}));

interface ProductSerialsTabProps {
    barcodeOpen: boolean;
    onBarcodeOpenChange: (open: boolean) => void;
}

export function ProductSerialsTab({
    barcodeOpen,
    onBarcodeOpenChange,
}: Readonly<ProductSerialsTabProps>) {
    const { can } = usePermissions();
    const canEdit = can('product_serial.edit');

    const crud = useCrudPage<ProductSerial, ProductSerialFormData>({
        entityName: 'Product Serial',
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

    const [traceTarget, setTraceTarget] = useState<ProductSerial | null>(null);

    const columns = useMemo(
        () =>
            createProductSerialColumns({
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
                    key: 'page.product_serials.search_placeholder',
                    fallback: 'Search serial, product, or warehouse...',
                },
            ),
            createProductFilterField(),
            createWarehouseFilterField(),
            createSelectFilterField(
                'status',
                { key: 'column.status', fallback: 'Status' },
                SERIAL_STATUS_OPTIONS,
                { key: 'filter.all_statuses', fallback: 'All statuses' },
            ),
        ],
        [],
    );

    return (
        <>
            <DataTable<ProductSerial>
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
                entityName="Product Serial"
            />
            <ProductSerialFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isUpdating}
            />
            <TraceabilityTimelineDialog
                open={traceTarget !== null}
                onClose={() => setTraceTarget(null)}
                title={traceTarget?.serial_number ?? ''}
                endpoint={
                    traceTarget
                        ? `${API_ENDPOINT}/${traceTarget.ulid}/trace`
                        : null
                }
                queryKey={['product-serial-trace', traceTarget?.ulid ?? '']}
                renderSummary={() =>
                    traceTarget ? (
                        <TraceSummary
                            kind="serial"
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
