'use client';

import axios from '@/lib/axios';
import { type PayrollRun } from '@/types/hr-payroll';
import { useQuery } from '@tanstack/react-query';

/**
 * Detail run segar dari API (kunci `ulid`). Kunci query berawalan `payroll-runs`
 * sehingga ikut tersegarkan oleh invalidasi aksi workflow.
 */
export function usePayrollRunDetail(ulid: string) {
    return useQuery<PayrollRun>({
        queryKey: ['payroll-runs', 'detail', ulid],
        queryFn: async () => {
            const response = await axios.get<{ data: PayrollRun }>(
                `/api/payroll-runs/${ulid}`,
            );

            return response.data.data;
        },
    });
}
