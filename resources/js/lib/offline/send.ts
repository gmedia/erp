import axiosInstance from '@/lib/axios';
import { isAxiosError } from 'axios';
import type { QueueItem } from './queue';
import { IDEMPOTENCY_HEADER, type SendResult } from './replay';

/**
 * Pengirim HTTP tunggal untuk replay antrean. Dipakai scheduler dan aksi retry manual agar
 * keduanya memakai header `Idempotency-Key` dan pemetaan galat yang sama.
 */
export async function sendQueuedItemOverHttp(
    item: QueueItem,
): Promise<SendResult> {
    try {
        const response = await axiosInstance.request({
            method: item.method,
            url: item.url,
            data: item.body ?? undefined,
            headers: { [IDEMPOTENCY_HEADER]: item.clientMutationId },
        });

        return { status: response.status };
    } catch (error) {
        if (!isAxiosError(error) || !error.response) {
            throw error;
        }

        const data = error.response.data as
            | { error_code?: unknown; message?: unknown }
            | undefined;

        return {
            status: error.response.status,
            errorCode:
                typeof data?.error_code === 'string' ? data.error_code : null,
            message: typeof data?.message === 'string' ? data.message : null,
        };
    }
}
