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
    const page = meta?.current_page ?? table.page;
    const perPage = meta?.per_page ?? table.perPage;
    const total = meta?.total ?? 0;
    const pagination = {
        page,
        per_page: perPage,
        total,
        last_page: meta?.last_page ?? 1,
        // Sebagian API daftar tidak mengirim `from`/`to`.
        from: meta?.from ?? (total === 0 ? 0 : (page - 1) * perPage + 1),
        to: meta?.to ?? Math.min(page * perPage, total),
    };

    return {
        table,
        query,
        filters,
        pagination,
        rows: query.data?.data ?? [],
        /** Terapkan isi modal Filter sekaligus; kunci yang tidak dikirim dikosongkan. */
        applyFilters: (next: Record<string, string | number | undefined>) => {
            setFilters(
                Object.fromEntries(
                    Object.keys(params).map((key) => [
                        key,
                        String(next[key] ?? ''),
                    ]),
                ),
            );
            table.setPage(1);
        },
        reset: () => {
            table.resetSearch();
            setFilters(emptyFilters());
        },
    };
}

export type FinanceListState<T> = ReturnType<typeof useFinanceList<T>>;
