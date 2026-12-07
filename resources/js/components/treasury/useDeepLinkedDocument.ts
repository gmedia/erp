'use client';

import { useQuery } from '@tanstack/react-query';
import { useNavigate, useParams } from 'react-router-dom';

import axiosInstance from '@/lib/axios';

/**
 * Dokumen dari tautan notifikasi (`/{modul}/{ulid}`): dimuat lewat API detail dan dibuka di dialog.
 * `enabled=false` (mis. user ESS-only tanpa izin modul) tidak memanggil API detail agar tidak 403.
 * `close` mengembalikan URL ke daftar. Gagal memuat (mis. 404 lintas cabang) = tidak membuka apa pun.
 */
export function useDeepLinkedDocument<T>(
    apiEndpoint: string,
    listPath: string,
    options: { enabled?: boolean } = {},
) {
    const { enabled = true } = options;
    const { ulid } = useParams<{ ulid: string }>();
    const navigate = useNavigate();

    const query = useQuery({
        queryKey: ['treasury-deep-link', apiEndpoint, ulid],
        enabled: enabled && Boolean(ulid),
        retry: false,
        queryFn: async () => {
            const response = await axiosInstance.get<{ data: T }>(
                `${apiEndpoint}/${ulid}`,
            );

            return response.data.data;
        },
    });

    return {
        item: ulid && enabled ? (query.data ?? null) : null,
        close: () => {
            if (ulid) {
                void navigate(listPath, { replace: true });
            }
        },
    };
}
