import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

import { DataTable } from '@/components/common/DataTableCore';
import { paginationProps } from '@/components/common/list-table';
import { useTranslation } from '@/contexts/i18n-context';

type ListMeta = Parameters<typeof paginationProps>[0];

type RecruitmentDataTableProps<T> = {
    columns: ColumnDef<T>[];
    rows: T[];
    meta: ListMeta;
    table: {
        setPage: (page: number) => void;
        onPageSizeChange: (size: number) => void;
        onSearchChange: (value: string) => void;
        search: string;
        resetSearch: () => void;
    };
    isLoading: boolean;
    emptyState: string;
    entityName: string;
    getExtraActionItems?: (item: T) => ReactNode[];
};

/**
 * DataTable daftar recruitment (T6D-PR2, #1392). Menyatukan prop yang sama untuk
 * lowongan dan penawaran; hanya data, meta, dan teks kosong yang berbeda per halaman.
 */
export function RecruitmentDataTable<T>({
    columns,
    rows,
    meta,
    table,
    isLoading,
    emptyState,
    entityName,
    getExtraActionItems,
}: RecruitmentDataTableProps<T>) {
    const { t } = useTranslation();

    return (
        <DataTable<T>
            columns={columns}
            data={rows}
            pagination={paginationProps(meta)}
            onPageChange={table.setPage}
            onPageSizeChange={table.onPageSizeChange}
            onSearchChange={table.onSearchChange}
            filterValue={table.search}
            filters={{}}
            onFilterChange={() => undefined}
            onResetFilters={table.resetSearch}
            isLoading={isLoading}
            searchPlaceholder={t('page.recruitment.search_placeholder')}
            emptyState={emptyState}
            entityName={entityName}
            getExtraActionItems={getExtraActionItems}
        />
    );
}
