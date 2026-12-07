'use client';

import axios from '@/lib/axios';
import { type EmployeeLeaveBalance } from '@/types/hr-leave';
import { useQuery } from '@tanstack/react-query';

export const ESS_LEAVE_BALANCES_KEY = 'ess-leave-balances';

/** Saldo cuti tahun berjalan milik karyawan login (`/api/ess/leave-balances`). */
export function useEssLeaveBalances() {
    return useQuery({
        queryKey: [ESS_LEAVE_BALANCES_KEY],
        queryFn: async () => {
            const response = await axios.get<{ data: EmployeeLeaveBalance[] }>(
                '/api/ess/leave-balances',
            );
            return response.data.data;
        },
    });
}
