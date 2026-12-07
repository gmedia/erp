'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type EmployeeHrProfile } from '@/types/hr-profile';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';
import { toast } from 'sonner';

const baseKey = (employeeId: number) => ['employee-hr-profile', employeeId];

/** Employee tidak punya kolom ulid: route key backend `employees/{employee}` adalah id numerik. */
const endpoint = (employeeId: number) =>
    `/api/employees/${employeeId}/hr-profile`;

/**
 * Profil HR satu karyawan. Default tampil ter-masking (UU PDP); `reveal` meminta
 * nilai asli dan butuh izin `hr_payroll.view_sensitive`. Nilai asli tidak di-cache
 * (gcTime 0) dan seluruh cache dibuang saat drawer ditutup.
 */
export function useEmployeeHrProfile(employeeId: number, reveal: boolean) {
    const queryClient = useQueryClient();

    useEffect(
        () => () => {
            queryClient.removeQueries({ queryKey: baseKey(employeeId) });
        },
        [queryClient, employeeId],
    );

    return useQuery<EmployeeHrProfile | null>({
        queryKey: [...baseKey(employeeId), reveal ? 'revealed' : 'masked'],
        gcTime: reveal ? 0 : 5 * 60 * 1000,
        // Pindah tab/reconnect tidak boleh refetch: `?reveal=1` menulis audit log
        // `hr.pii_revealed` dan refetch me-reset form (input belum tersimpan hilang).
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
        retry: reveal ? false : undefined,
        queryFn: async ({ signal }) => {
            const response = await axios.get<{
                data: EmployeeHrProfile | null;
            }>(endpoint(employeeId), {
                signal,
                params: reveal ? { reveal: 1 } : undefined,
            });
            return response.data.data;
        },
    });
}

export function useSaveEmployeeHrProfile(
    employeeId: number,
    onSaved: () => void,
) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await axios.put<{ data: EmployeeHrProfile }>(
                endpoint(employeeId),
                payload,
            );
            return response.data.data;
        },
        onSuccess: () => {
            // refetchType 'none': menyimpan saat `reveal=true` tidak boleh memicu
            // GET `?reveal=1` susulan (audit log `hr.pii_revealed` palsu).
            void queryClient.invalidateQueries({
                queryKey: baseKey(employeeId),
                refetchType: 'none',
            });
            toast.success(
                translateOr(
                    t,
                    'page.employees.hr_profile.saved',
                    'HR profile saved.',
                ),
            );
            onSaved();
        },
        onError: (error) => {
            handleApiError(
                error,
                translateOr(
                    t,
                    'page.employees.hr_profile.save_failed',
                    'Failed to save the HR profile.',
                ),
            );
        },
    });
}
