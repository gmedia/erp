'use client';

import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { type ProductSerialFormData } from '@/utils/schemas';
import { useMemo, useState } from 'react';
import { LotSerialDataTable } from './LotSerialDataTable';
import {
    createProductSerialColumns,
    type ProductSerial,
} from './ProductSerialColumns';
import { ProductSerialFormDialog } from './ProductSerialFormDialog';
import { createLotSerialFilterFields } from './lot-serial-filters';
import { SERIAL_STATUSES } from './lot-serial-helpers';

const API_ENDPOINT = '/api/product-serials';
const QUERY_KEY = ['product-serials'];
const DEFAULT_COLUMN_VISIBILITY = { warehouse: false, lot: false };
const SERIAL_STATUS_OPTIONS = SERIAL_STATUSES.map((value) => ({
    value,
    label: { key: `page.product_serials.status_${value}`, fallback: value },
}));

export function ProductSerialsTab() {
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

    const filterFields = useMemo(
        () =>
            createLotSerialFilterFields(
                {
                    key: 'page.product_serials.search_placeholder',
                    fallback: 'Search serial, product, or warehouse...',
                },
                SERIAL_STATUS_OPTIONS,
            ),
        [],
    );

    return (
        <LotSerialDataTable<ProductSerial>
            kind="serial"
            entityName="Product Serial"
            columns={columns}
            crud={crud}
            filterFields={filterFields}
            defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
            apiEndpoint={API_ENDPOINT}
            queryKeyPrefix="product-serial-trace"
            traceTarget={traceTarget}
            onTraceTargetChange={setTraceTarget}
            traceTitle={(item) => item.serial_number}
            form={
                <ProductSerialFormDialog
                    open={crud.isFormOpen}
                    onOpenChange={crud.handleFormClose}
                    entity={crud.selectedItem}
                    onSubmit={crud.handleFormSubmit}
                    isLoading={crud.isUpdating}
                />
            }
        />
    );
}
