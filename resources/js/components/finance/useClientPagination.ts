import { useState } from 'react';

/**
 * Pagination di sisi klien untuk daftar kecil yang API-nya mengirim semua baris
 * sekaligus. Bentuk `pagination` sama dengan yang diminta `DataTable`.
 */
export function useClientPagination<T>(
    rows: readonly T[],
    initialPerPage = 15,
) {
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(initialPerPage);
    const total = rows.length;
    const lastPage = Math.max(1, Math.ceil(total / perPage));
    const current = Math.min(page, lastPage);
    const start = (current - 1) * perPage;

    return {
        pageRows: rows.slice(start, start + perPage),
        pagination: {
            page: current,
            per_page: perPage,
            total,
            last_page: lastPage,
            from: total === 0 ? 0 : start + 1,
            to: Math.min(start + perPage, total),
        },
        setPage,
        onPageSizeChange: (value: number) => {
            setPerPage(value);
            setPage(1);
        },
    };
}
