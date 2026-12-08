'use client';

import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';

/** Peta id perusahaan -> nama untuk kolom cakupan; kosong bila pengguna tidak berizin `company`. */
export function useCompanyNames(): Record<number, string> {
    const { can } = usePermissions();
    const query = useQuery({
        queryKey: ['companies', 'name-lookup'],
        enabled: can('company'),
        staleTime: 60_000,
        retry: false,
        queryFn: async () => {
            const response = await axios.get('/api/companies', {
                params: { per_page: 100 },
            });

            return (response.data?.data ?? []) as Array<{
                id: number;
                name: string;
            }>;
        },
    });

    return useMemo(
        () =>
            Object.fromEntries(
                (query.data ?? []).map((company) => [company.id, company.name]),
            ),
        [query.data],
    );
}
