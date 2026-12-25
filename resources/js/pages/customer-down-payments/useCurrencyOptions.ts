'use client';

import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { BASE_CURRENCY_CODE } from './customer-down-payments-helpers';

interface ActiveCurrencyRow {
    code: string;
    name: string | null;
}

export interface CurrencyOption {
    value: string;
    label: string;
}

/**
 * Opsi mata uang dari master aktif bila pengguna boleh melihat master mata uang.
 * IDR selalu tersedia dan mata uang terpilih tetap ditampilkan walau daftar tidak dimuat.
 */
export function useCurrencyOptions(selected: string): CurrencyOption[] {
    const { can } = usePermissions();
    const canList = can('currency');
    const { data } = useQuery<ActiveCurrencyRow[]>({
        queryKey: ['currencies', 'active'],
        enabled: canList,
        queryFn: async () => {
            const response = await axios.get<{ data: ActiveCurrencyRow[] }>(
                '/api/currencies',
                { params: { is_active: 1, per_page: 100 } },
            );

            return response.data.data ?? [];
        },
    });

    return useMemo(() => {
        const options = new Map<string, string>();
        options.set(BASE_CURRENCY_CODE, BASE_CURRENCY_CODE);

        for (const row of data ?? []) {
            const code = row.code.trim().toUpperCase();

            if (code === '') {
                continue;
            }

            options.set(code, row.name ? `${code} - ${row.name}` : code);
        }

        const normalizedSelected = selected.trim().toUpperCase();

        if (normalizedSelected !== '' && !options.has(normalizedSelected)) {
            options.set(normalizedSelected, normalizedSelected);
        }

        return [...options.entries()].map(([value, label]) => ({
            value,
            label,
        }));
    }, [data, selected]);
}
