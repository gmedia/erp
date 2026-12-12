import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import axios from '@/lib/axios';

import type { PaginatedResponse, WarehouseOption } from './wms-types';

export type WmsPaginationMeta = {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
};

export function useWmsWarehouseOptions(scope: string) {
    return useQuery({
        queryKey: [scope, 'warehouses'],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<WarehouseOption>
            >('/api/warehouses', { params: { per_page: 100 } });

            return data.data;
        },
    });
}

export function useWmsListTable(initialPerPage = 25) {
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

export function wmsPaginationProps(meta: WmsPaginationMeta | undefined) {
    return {
        page: meta?.current_page ?? 1,
        per_page: meta?.per_page ?? 25,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from: meta?.from ?? 0,
        to: meta?.to ?? 0,
    };
}
