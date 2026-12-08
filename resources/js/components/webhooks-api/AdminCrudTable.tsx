'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { createSimpleEntityFilterFields } from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

interface AdminCrudTableProps<T extends object, F = unknown> {
    crud: CrudPageState<T, F, FilterState>;
    columns: ColumnDef<T>[];
    entityName: string;
    searchPlaceholder: TranslatableLabel;
    onAdd?: () => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    canEdit?: (item: T) => boolean;
    canDelete?: (item: T) => boolean;
    getExtraActionItems?: (item: T) => ReactNode[];
}

/**
 * DataTable admin (per_page 15 dari `useCrudPage`) tanpa ekspor. Aksi baris
 * diteruskan ke DataTable agar menu `...` desktop dan kartu mobile identik.
 */
export function AdminCrudTable<T extends object, F = unknown>({
    crud,
    columns,
    entityName,
    searchPlaceholder,
    onAdd,
    onEdit,
    onDelete,
    canEdit,
    canDelete,
    getExtraActionItems,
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
            onEdit={onEdit}
            onDelete={onDelete}
            canEdit={canEdit}
            canDelete={canDelete}
            getExtraActionItems={getExtraActionItems}
        />
    );
}
