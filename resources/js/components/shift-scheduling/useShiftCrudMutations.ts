import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';

type ShiftCrudRecord = { ulid: string };

type UseShiftCrudMutationsOptions<T extends ShiftCrudRecord> = {
    /** Path koleksi, mis. `/api/shift-patterns`. */
    endpoint: string;
    /** Kunci query TanStack yang di-invalidate setelah save/delete. */
    queryKey: string;
    savedKey: string;
    deletedKey: string;
    /** Dipanggil setelah save berhasil (mis. tutup dialog). */
    onSaved: () => void;
    /** Dipanggil setelah delete berhasil (mis. tutup konfirmasi). */
    onDeleted: () => void;
    /** Rekaman yang sedang diubah; `null` = buat baru. */
    editing?: T | null;
};

/**
 * Mutasi simpan (buat/ubah) dan hapus untuk modul Shift Scheduling.
 * Pola yang sama dipakai halaman pola shift dan aturan lembur.
 */
export function useShiftCrudMutations<T extends ShiftCrudRecord>({
    endpoint,
    queryKey,
    savedKey,
    deletedKey,
    onSaved,
    onDeleted,
    editing = null,
}: UseShiftCrudMutationsOptions<T>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: [queryKey] });
    };

    const saveMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            if (editing === null) {
                await axios.post(endpoint, payload);
            } else {
                await axios.put(`${endpoint}/${editing.ulid}`, payload);
            }
        },
        onSuccess: () => {
            toast.success(t(savedKey));
            onSaved();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const deleteMutation = useMutation({
        mutationFn: async (record: T) => {
            await axios.delete(`${endpoint}/${record.ulid}`);
        },
        onSuccess: () => {
            toast.success(t(deletedKey));
            onDeleted();
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    return { saveMutation, deleteMutation, invalidate };
}
