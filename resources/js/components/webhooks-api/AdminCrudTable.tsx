'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { createSimpleEntityFilterFields } from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import type { ColumnDef } from '@tanstack/react-table';

interface AdminCrudTableProps<T extends object, F = unknown> {
    crud: CrudPageState<T, F, FilterState>;
    columns: ColumnDef<T>[];
    entityName: string;
    searchPlaceholder: TranslatableLabel;
    onAdd?: () => void;
}

/** DataTable admin (per_page 15 dari `useCrudPage`) tanpa ekspor; aksi baris lewat kolom kustom. */
export function AdminCrudTable<T extends object, F = unknown>({
    crud,
    columns,
    entityName,
    searchPlaceholder,
    onAdd,
}: Readonly<AdminCrudTableProps<T, F>>) {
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
            onFilterChange={(next) =>
                crud.handleFilterChange(next as Partial<typeof crud.filters>)
            }
            onResetFilters={crud.resetFilters}
            filterFields={createSimpleEntityFilterFields(searchPlaceholder)}
            exportEndpoint=""
            entityName={entityName}
            onAdd={onAdd}
        />
    );
}
