'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { type FieldDescriptor } from '@/components/common/filters';
import { useCrudPage } from '@/hooks/useCrudPage';
import { type ColumnDef } from '@tanstack/react-table';

interface PayrollRateTableProps<T extends object> {
    endpoint: string;
    queryKey: string[];
    entityName: string;
    columns: ColumnDef<T>[];
    filterFields?: FieldDescriptor[];
    initialFilters?: Record<string, string>;
}

/**
 * Tabel tarif payroll hanya-baca (TER, Pasal 17, PTKP, BPJS) dengan paginasi server
 * `per_page: 15`. Tarif adalah data referensi: pencarian toolbar disembunyikan dan
 * penyaringan memakai kolom filter yang relevan saja.
 */
export function PayrollRateTable<T extends object>({
    endpoint,
    queryKey,
    entityName,
    columns,
    filterFields = [],
    initialFilters = {},
}: Readonly<PayrollRateTableProps<T>>) {
    const crud = useCrudPage<T, never>({
        entityName,
        apiEndpoint: endpoint,
        queryKey,
        identifierKey: 'ulid',
        initialFilters,
        initialPagination: { page: 1, per_page: 15 },
    });

    return (
        <DataTable<T>
            columns={columns}
            data={crud.data}
            pagination={crud.tablePagination}
            onPageChange={crud.handlePageChange}
            onPageSizeChange={crud.handlePageSizeChange}
            onSearchChange={crud.handleSearchChange}
            isLoading={crud.isLoading}
            filterValue={crud.filterValue}
            filters={crud.filters}
            onFilterChange={crud.handleFilterChange}
            onResetFilters={crud.resetFilters}
            filterFields={filterFields}
            entityName={entityName}
            exportEndpoint=""
            hideSearch
        />
    );
}
