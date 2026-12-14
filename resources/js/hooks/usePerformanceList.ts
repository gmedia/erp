'use client';

import {
    type ListPaginationMeta,
    paginationProps,
    useListTable,
} from '@/components/common/list-table';
import type { PaginatedResponse } from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

export function usePerformanceList<T>(
    queryKey: string,
    endpoint: string,
    perPage = 25,
) {
    const table = useListTable(perPage);

    const query = useQuery({
        queryKey: [queryKey, table.page, table.perPage],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<T>>(endpoint, {
                params: { page: table.page, per_page: table.perPage },
            });

            return data;
        },
    });

    const meta: ListPaginationMeta | undefined = query.data?.meta;

    const tableProps = {
        data: query.data?.data ?? [],
        pagination: paginationProps(meta),
        onPageChange: table.setPage,
        onPageSizeChange: table.onPageSizeChange,
        onSearchChange: table.onSearchChange,
        filterValue: table.search,
        filters: {},
        onFilterChange: () => undefined,
        onResetFilters: () => table.resetSearch(),
        isLoading: query.isLoading,
    };

    return { table, query, tableProps };
}

type Ulidable = { ulid: string };

export function usePerformanceCrud<T extends Ulidable, F>(
    queryKey: string,
    endpoint: string,
    callbacks: { onSaved: () => void; onDeleted: () => void },
) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: [queryKey] });
    };

    const saveMutation = useMutation({
        mutationFn: async ({
            editing,
            payload,
        }: {
            editing: T | null;
            payload: F;
        }) => {
            if (editing === null) {
                await axios.post(endpoint, payload);
            } else {
                await axios.put(`${endpoint}/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t('performance.ui.saved'));
            callbacks.onSaved();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: T) => {
            await axios.delete(`${endpoint}/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t('performance.ui.deleted'));
            callbacks.onDeleted();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    return { saveMutation, deleteMutation };
}
