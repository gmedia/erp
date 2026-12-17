'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    paginationProps,
    type ListPaginationMeta,
} from '@/components/common/list-table';
import { useTranslation } from '@/contexts/i18n-context';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

type ManufacturingListTableState = {
    page: number;
    perPage: number;
    search: string;
    setPage: (page: number) => void;
    onPageSizeChange: (perPage: number) => void;
    onSearchChange: (search: string) => void;
    resetSearch: () => void;
};

export function ManufacturingDataTable<T>({
    columns,
    data,
    meta,
    table,
    isLoading,
    entityName,
    onAdd,
    onEdit,
    onDelete,
    canEdit,
    canDelete,
    getExtraActionItems,
    extraToolbarActions,
    emptyState,
    hideSearch,
    searchPlaceholder,
    onResetFilters,
    mobileLayout,
    footer,
    defaultColumnVisibility,
}: Readonly<{
    columns: ColumnDef<T>[];
    data: T[];
    meta?: ListPaginationMeta;
    table: ManufacturingListTableState;
    isLoading?: boolean;
    entityName: string;
    onAdd?: () => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    canEdit?: (item: T) => boolean;
    canDelete?: (item: T) => boolean;
    getExtraActionItems?: (item: T) => ReactNode[];
    extraToolbarActions?: ReactNode;
    emptyState?: ReactNode;
    hideSearch?: boolean;
    searchPlaceholder?: string;
    onResetFilters?: () => void;
    mobileLayout?: 'cards' | 'table';
    footer?: ReactNode;
    defaultColumnVisibility?: Record<string, boolean>;
}>) {
    const { t } = useTranslation();

    return (
        <DataTable<T>
            columns={columns}
            data={data}
            pagination={paginationProps(meta)}
            onPageChange={table.setPage}
            onPageSizeChange={table.onPageSizeChange}
            onSearchChange={table.onSearchChange}
            filterValue={table.search}
            filters={{}}
            onFilterChange={() => undefined}
            onResetFilters={onResetFilters ?? table.resetSearch}
            isLoading={isLoading}
            onAdd={onAdd}
            onEdit={onEdit}
            onDelete={onDelete}
            canEdit={canEdit}
            canDelete={canDelete}
            getExtraActionItems={getExtraActionItems}
            extraToolbarActions={extraToolbarActions}
            emptyState={emptyState}
            hideSearch={hideSearch}
            searchPlaceholder={searchPlaceholder ?? t('common.search')}
            entityName={entityName}
            mobileLayout={mobileLayout}
            footer={footer}
            defaultColumnVisibility={defaultColumnVisibility}
        />
    );
}
