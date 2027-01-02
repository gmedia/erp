'use client';

import {
    useFinanceList,
    type FinanceListOptions,
} from '@/components/finance/useFinanceList';

/**
 * State daftar Support Ticket beserta prop `DataTable` yang sudah terikat ke
 * `useFinanceList`, agar halaman daftar dan panel eskalasi tidak mengulang blok
 * prop tabel yang sama.
 */
export function useSupportTicketList<T>(options: Readonly<FinanceListOptions>) {
    const list = useFinanceList<T>(options);
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        list;

    return {
        ...list,
        tableProps: {
            data: rows,
            pagination,
            onPageChange: table.setPage,
            onPageSizeChange: table.onPageSizeChange,
            onSearchChange: table.onSearchChange,
            isLoading: query.isLoading,
            filterValue: table.search,
            filters,
            onFilterChange: applyFilters,
            onResetFilters: reset,
        },
    };
}
