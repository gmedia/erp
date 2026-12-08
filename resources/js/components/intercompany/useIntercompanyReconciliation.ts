'use client';

import axiosInstance from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import {
    INTERCOMPANY_TX_ENDPOINT,
    type ReconciliationResult,
} from './intercompany-helpers';

export interface ReconciliationParams {
    as_of_date?: string;
    date_from?: string;
}

/** Rekonsiliasi per pasangan entitas; `as_of_date` kosong = hari ini (ditentukan server). */
export function useIntercompanyReconciliation(
    params: ReconciliationParams,
    options: { enabled?: boolean } = {},
) {
    return useQuery<ReconciliationResult>({
        queryKey: ['intercompany-reconciliation', params],
        enabled: options.enabled ?? true,
        queryFn: async () => {
            const response = await axiosInstance.get<{
                data: ReconciliationResult;
            }>(`${INTERCOMPANY_TX_ENDPOINT}/reconciliation`, {
                params: {
                    ...(params.as_of_date
                        ? { as_of_date: params.as_of_date }
                        : {}),
                    ...(params.date_from
                        ? { date_from: params.date_from }
                        : {}),
                },
            });
            return response.data.data;
        },
    });
}
