'use client';

import { useListTable } from '@/components/common/list-table';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

export interface FinanceListResponse<T> {
    data: T[];
    meta?: {
        current_page?: number;
        per_page?: number;
        total?: number;
        last_page?: number;
        from?: number;
        to?: number;
    };
}

export interface FinanceListOptions {
    endpoint: string;
    queryKey: readonly string[];
    /** Kunci filter di UI -> nama parameter query API. */
    params: Readonly<Record<string, string>>;
}

const blankToUndefined = (value: string | undefined) =>
    value === undefined || value === '' ? undefined : value;

/**
 * State daftar Kontrabon/Giro Mundur: pagination + pencarian (`useListTable`),
 * filter bernama, dan query API yang ikut berubah saat filter berganti.
 */
export function useFinanceList<T>({
    endpoint,
    queryKey,
    params,
}: Readonly<FinanceListOptions>) {
    const table = useListTable(15);
    const emptyFilters = () =>
        Object.fromEntries(Object.keys(params).map((key) => [key, '']));
    const [filters, setFilters] =
        useState<Record<string, string>>(emptyFilters);

    const query = useQuery<FinanceListResponse<T>>({
        queryKey: [
            ...queryKey,
            'list',
            table.page,
            table.perPage,
            table.search,
            filters,
        ],
        queryFn: async () => {
            const response = await axios.get<FinanceListResponse<T>>(endpoint, {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    search: blankToUndefined(table.search),
                    ...Object.fromEntries(
                        Object.entries(params).map(([key, param]) => [
                            param,
                            blankToUndefined(filters[key]),
                        ]),
                    ),
                },
            });

            return response.data;
        },
    });

    const meta = query.data?.meta;
    const pagination = {
        page: meta?.current_page ?? table.page,
        per_page: meta?.per_page ?? table.perPage,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from: meta?.from ?? 0,
        to: meta?.to ?? 0,
    };

    return {
        table,
        query,
        filters,
        pagination,
        rows: query.data?.data ?? [],
        setFilter: (key: string, value: string) => {
            setFilters((previous) => ({ ...previous, [key]: value }));
            table.setPage(1);
        },
        reset: () => {
            table.resetSearch();
            setFilters(emptyFilters());
        },
    };
}

export type FinanceListState<T> = ReturnType<typeof useFinanceList<T>>;
