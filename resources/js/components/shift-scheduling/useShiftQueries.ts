import { useQuery } from '@tanstack/react-query';

import axios from '@/lib/axios';

import type { Paginated, WorkShiftOption } from './types';

type ShiftListTable = {
    page: number;
    perPage: number;
    search: string;
};

export function useShiftListQuery<T>({
    queryKey,
    endpoint,
    table,
    enabled,
    withSearch = false,
}: {
    queryKey: string;
    endpoint: string;
    table: ShiftListTable;
    enabled: boolean;
    withSearch?: boolean;
}) {
    return useQuery({
        queryKey: withSearch
            ? [queryKey, table.page, table.perPage, table.search]
            : [queryKey, table.page, table.perPage],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<T>>(endpoint, {
                params: {
                    page: table.page,
                    per_page: table.perPage,
                    ...(withSearch
                        ? {
                              search:
                                  table.search === ''
                                      ? undefined
                                      : table.search,
                          }
                        : {}),
                },
            });

            return data;
        },
        enabled,
    });
}

export function useWorkShiftOptions(enabled: boolean) {
    return useQuery({
        queryKey: ['work-shifts', 'options'],
        queryFn: async () => {
            const { data } = await axios.get<Paginated<WorkShiftOption>>(
                '/api/work-shifts',
                { params: { per_page: 100 } },
            );

            return data.data;
        },
        enabled,
    });
}
