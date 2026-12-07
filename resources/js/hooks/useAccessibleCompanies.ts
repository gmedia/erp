import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { type Company } from '@/types/company';
import { useQuery } from '@tanstack/react-query';

/** Prefiks `['companies']` agar invalidasi CRUD perusahaan ikut menyegarkan daftar ini. */
export const ACCESSIBLE_COMPANIES_QUERY_KEY = ['companies', 'accessible'];

/**
 * Perusahaan aktif yang boleh diakses pengguna. Hanya dipanggil bila pengguna punya izin
 * `company` dan `view_all_companies`; selain itu query tidak berjalan (tanpa 403 / toast).
 */
export function useAccessibleCompanies() {
    const { can } = usePermissions();
    const enabled = can('company') && can('view_all_companies');

    const query = useQuery<Company[]>({
        queryKey: ACCESSIBLE_COMPANIES_QUERY_KEY,
        enabled,
        queryFn: async () => {
            const response = await axios.get('/api/companies', {
                params: { per_page: 100, is_active: 1 },
            });

            return (response.data?.data ?? []) as Company[];
        },
    });

    return {
        companies: enabled ? (query.data ?? []) : [],
        enabled,
        isSuccess: enabled && query.isSuccess,
    };
}
