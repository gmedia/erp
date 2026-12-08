'use client';

import axiosInstance from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import {
    INTERCOMPANY_TX_ENDPOINT,
    INTERCOMPANY_TX_QUERY_KEY,
    type IntercompanyTransactionItem,
} from './intercompany-helpers';

export interface IntercompanySummary {
    total: number;
    pending: number;
    /** Volume terposting per kode mata uang (dokumen lintas mata uang tidak dijumlah). */
    postedVolume: Array<{ currency: string; amount: number }>;
}

interface ListResponse {
    data: IntercompanyTransactionItem[];
    meta?: { total?: number };
}

async function fetchList(params: Record<string, unknown>) {
    const response = await axiosInstance.get<ListResponse>(
        INTERCOMPANY_TX_ENDPOINT,
        { params },
    );
    return response.data;
}

/** Ringkasan KPI dihitung dari endpoint daftar (total/menunggu) dan 100 transaksi terposting terbaru. */
export function useIntercompanySummary() {
    return useQuery<IntercompanySummary>({
        queryKey: [...INTERCOMPANY_TX_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const [all, pending, posted] = await Promise.all([
                fetchList({ per_page: 1 }),
                fetchList({ per_page: 1, status: 'pending_approval' }),
                fetchList({ per_page: 100, status: 'posted' }),
            ]);

            const totals = new Map<string, number>();
            for (const row of posted.data) {
                totals.set(
                    row.currency.code,
                    (totals.get(row.currency.code) ?? 0) + Number(row.amount),
                );
            }

            return {
                total: all.meta?.total ?? all.data.length,
                pending: pending.meta?.total ?? pending.data.length,
                postedVolume: [...totals].map(([currency, amount]) => ({
                    currency,
                    amount,
                })),
            };
        },
    });
}
