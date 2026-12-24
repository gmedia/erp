import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { JournalEntry } from '@/types/journal-entry';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

export interface JournalEntryReversalPayload {
    reversal_date: string | null;
    reason: string | null;
}

/** Detail jurnal; baris daftar tidak memuat kelayakan dan tautan pembalikan. */
export function useJournalEntryDetail(
    ulid: string | undefined,
    enabled: boolean,
) {
    return useQuery({
        queryKey: ['journal-entries', 'detail', ulid],
        enabled: enabled && ulid !== undefined,
        queryFn: async () => {
            const response = await axiosInstance.get<{ data: JournalEntry }>(
                `/api/journal-entries/${ulid}`,
            );

            return response.data.data;
        },
    });
}

/** Posting jurnal pembalik; `data` hasil mutasi adalah jurnal pembalik yang baru. */
export function useReverseJournalEntry(ulid: string) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async (payload: JournalEntryReversalPayload) => {
            const response = await axiosInstance.post<{ data: JournalEntry }>(
                `/api/journal-entries/${ulid}/reverse`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async (data) => {
            toast.success(
                t('page.journal_entries.reverse.success', {
                    number: data.entry_number,
                }),
            );
            // Riwayat tidak ditunggu: pengguna tanpa izin log audit akan menahan dialog selama percobaan ulang.
            void queryClient.invalidateQueries({
                queryKey: ['audit-logs', 'journal-entry'],
            });
            await queryClient.invalidateQueries({
                queryKey: ['journal-entries'],
            });
        },
    });
}
