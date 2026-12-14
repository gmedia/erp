import axiosInstance from '@/lib/axios';
import { isAxiosError } from 'axios';
import {
    IDEMPOTENCY_HEADER,
    startReplayScheduler,
    type MutationSender,
    type SendResult,
} from './replay';

/**
 * Pengirim produksi: memakai axios yang sama dengan aplikasi (token + header perusahaan ikut).
 * Respons non-2xx dikembalikan sebagai hasil, bukan lemparan, agar replay memutuskan sendiri.
 * Hanya galat jaringan yang dilempar.
 */
export const axiosMutationSender: MutationSender = async (item) => {
    try {
        const response = await axiosInstance.request({
            method: item.method,
            url: item.url,
            data: item.body ?? undefined,
            headers: { [IDEMPOTENCY_HEADER]: item.clientMutationId },
            validateStatus: () => true,
        });

        return toResult(response.status, response.data);
    } catch (error) {
        if (isAxiosError(error) && error.response) {
            return toResult(error.response.status, error.response.data);
        }

        throw error;
    }
};

function toResult(status: number, data: unknown): SendResult {
    const code =
        data !== null &&
        typeof data === 'object' &&
        typeof (data as { error_code?: unknown }).error_code === 'string'
            ? (data as { error_code: string }).error_code
            : null;

    return { status, errorCode: code };
}

/**
 * Pasang pemicu flush antrean offline (event online, saat mulai, dan interval). Panggil sekali
 * dari bootstrap aplikasi. Mengembalikan fungsi berhenti.
 */
export function startOfflineReplay(): () => void {
    return startReplayScheduler({ send: axiosMutationSender });
}
