'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { type FieldDescriptor } from '@/components/common/filters';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { type FilterState } from '@/hooks/useCrudFilters';
import { type CrudPageState } from '@/hooks/useCrudPage';
import { type ColumnDef } from '@tanstack/react-table';
import { type ReactNode } from 'react';

interface HrPayrollCrudTabProps<T extends object, F> {
    crud: CrudPageState<T, F, FilterState>;
    columns: ColumnDef<T>[];
    filterFields: FieldDescriptor[];
    entityName: string;
    onAdd?: () => void;
    onView?: (item: T) => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    /** Penjaga per baris untuk Ubah/Hapus (menu desktop dan kartu ponsel); default: selalu boleh. */
    canEditRow?: (item: T) => boolean;
    canDeleteRow?: (item: T) => boolean;
    /** Kolom yang disembunyikan di tabel desktop secara default (tetap bisa dinyalakan via Kolom). */
    defaultColumnVisibility?: Record<string, boolean>;
    /** Dialog form buat/ubah milik tab. */
    form: ReactNode;
    /** Dialog tambahan (mis. detail) milik tab. */
    children?: ReactNode;
}

/**
 * Kerangka tab daftar HR/payroll: DataTable bersama `useCrudPage` (per_page 15),
 * dialog form, dan dialog hapus. Dipakai Komponen Gaji, Gaji Karyawan, dan Payroll Run
 * agar kerangka JSX tidak diduplikasi (SonarCloud CPD).
 */
export function HrPayrollCrudTab<T extends object, F>({
    crud,
    columns,
    filterFields,
    entityName,
    onAdd,
    onView,
    onEdit,
    onDelete,
    canEditRow,
    canDeleteRow,
    defaultColumnVisibility,
    form,
    children,
}: Readonly<HrPayrollCrudTabProps<T, F>>) {
    return (
        <>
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
                onAdd={onAdd}
                onView={onView}
                onEdit={onEdit}
                onDelete={onDelete}
                canEdit={canEditRow}
                canDelete={canDeleteRow}
                defaultColumnVisibility={defaultColumnVisibility}
            />

            {form}
            {children}

            <TreasuryCrudDeleteDialog
                itemToDelete={crud.itemToDelete}
                handleDeleteConfirm={crud.handleDeleteConfirm}
                handleDeleteCancel={crud.handleDeleteCancel}
                isDeleting={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
