'use client';

import axios from '@/lib/axios';
import { type CoretaxExportTemplate } from '@/types/tax';
import { useQuery } from '@tanstack/react-query';

export const CORETAX_EXPORT_TEMPLATES_KEY = ['coretax-export-templates'];

/**
 * Daftar templat ekspor Coretax (paginasi backend). Dipakai dialog batch untuk
 * membaca `is_u6_approved` templat yang dipilih, dan tab Template di halaman.
 */
export function useCoretaxExportTemplates(page = 1) {
    return useQuery<CoretaxExportTemplate[]>({
        queryKey: [...CORETAX_EXPORT_TEMPLATES_KEY, page],
        queryFn: async () => {
            const response = await axios.get('/api/coretax-export-templates', {
                params: { page },
            });

            return response.data.data as CoretaxExportTemplate[];
        },
        staleTime: 30_000,
    });
}
