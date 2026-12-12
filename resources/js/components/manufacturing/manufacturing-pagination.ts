'use client';

import type { ListPaginationMeta } from '@/components/common/list-table';

export function paginateManufacturingRows<T>(
    rows: T[],
    table: { page: number; perPage: number },
): { pagedRows: T[]; meta: ListPaginationMeta } {
    const totalRows = rows.length;
    const perPage = table.perPage;
    const lastPage = Math.max(1, Math.ceil(totalRows / perPage));
    const currentPage = Math.min(table.page, lastPage);
    const from = totalRows === 0 ? 0 : (currentPage - 1) * perPage + 1;
    const to = Math.min(currentPage * perPage, totalRows);
    const pagedRows = rows.slice(from === 0 ? 0 : from - 1, to);

    return {
        pagedRows,
        meta: {
            current_page: currentPage,
            per_page: perPage,
            total: totalRows,
            last_page: lastPage,
            from: from === 0 ? null : from,
            to: to === 0 ? null : to,
        },
    };
}
