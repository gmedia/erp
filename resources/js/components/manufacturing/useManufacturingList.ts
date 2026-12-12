'use client';

import axios from '@/lib/axios';
import type { ManufacturingPaginatedResponse } from '@/types/manufacturing-advanced';
import { useQuery } from '@tanstack/react-query';

export type ManufacturingListTable = {
    page: number;
    perPage: number;
    search: string;
    setPage: (page: number) => void;
    onPageSizeChange: (perPage: number) => void;
    onSearchChange: (search: string) => void;
    resetSearch: () => void;
};

export function useManufacturingList<T>({
    resource,
    table,
    filters = {},
    enabled = true,
}: Readonly<{
    resource: string;
    table: ManufacturingListTable;
    filters?: Record<string, string>;
    enabled?: boolean;
}>) {
    const params = Object.fromEntries(
        Object.entries(filters).map(([key, value]) => [
            key,
            value === '' ? undefined : value,
        ]),
    );

    return useQuery({
        queryKey: [
            resource,
            table.page,
            table.perPage,
            table.search,
            ...Object.values(filters),
        ],
        queryFn: async () => {
            const { data } = await axios.get<ManufacturingPaginatedResponse<T>>(
                `/api/${resource}`,
                {
                    params: {
                        page: table.page,
                        per_page: table.perPage,
                        search: table.search === '' ? undefined : table.search,
                        ...params,
                    },
                },
            );

            return data;
        },
        enabled,
    });
}
