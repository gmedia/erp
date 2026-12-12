import {
    paginationProps,
    useListTable,
    type ListPaginationMeta,
} from '@/components/common/list-table';
import { useQuery } from '@tanstack/react-query';

import axios from '@/lib/axios';

import type { PaginatedResponse, WarehouseOption } from './wms-types';

export type WmsPaginationMeta = ListPaginationMeta;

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

export const useWmsListTable = useListTable;

export const wmsPaginationProps = paginationProps;
