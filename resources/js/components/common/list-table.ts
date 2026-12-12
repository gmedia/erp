import { useState } from 'react';

export type ListPaginationMeta = {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
};

/**
 * State pagination/pencarian bersama untuk halaman daftar berbasis API.
 * Dipakai modul WMS dan Manufacturing agar perilaku tabel konsisten.
 */
export function useListTable(initialPerPage = 25) {
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(initialPerPage);
    const [search, setSearch] = useState('');

    return {
        page,
        perPage,
        search,
        setPage,
        onPageSizeChange: (value: number) => {
            setPerPage(value);
            setPage(1);
        },
        onSearchChange: (value: string) => {
            setSearch(value);
            setPage(1);
        },
        resetSearch: () => {
            setSearch('');
            setPage(1);
        },
    };
}

export function paginationProps(meta: ListPaginationMeta | undefined) {
    return {
        page: meta?.current_page ?? 1,
        per_page: meta?.per_page ?? 25,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from: meta?.from ?? 0,
        to: meta?.to ?? 0,
    };
}
