'use client';

import axiosInstance from '@/lib/axios';
import {
    discardRecord,
    enqueueMutation,
    listQueueRecords,
    retryNow,
    type QueueMethod,
    type QueueRecord,
} from '@/lib/offline/queue';
import {
    flushQueue,
    IDEMPOTENCY_HEADER,
    subscribeReplay,
    type ReplayEvent,
} from '@/lib/offline/replay';
import { sendQueuedItemOverHttp } from '@/lib/offline/send';
import { summarizeSync } from '@/lib/offline/sync-status';
import { incrementTelemetry } from '@/lib/offline/telemetry';
import { ulid } from '@/lib/offline/ulid';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { useCallback, useEffect, useState } from 'react';

/**
 * Pembungkus mutasi TanStack (T5C2-PR1, #1368).
 *
 * Aturan keputusan (sengaja sempit):
 * - Galat JARINGAN (tanpa respons): payload masuk antrean dengan `clientMutationId` baru, dan
 *   hook mengembalikan hasil `{ queued: true }` (optimistis) — mutasi dikirim saat online.
 * - Respons SERVER apa pun (2xx/4xx/409/5xx): dikembalikan sebagai error ke pemanggil. Galat
 *   validasi/izin tidak boleh diantrekan karena akan gagal berulang kali. Konflik versi
 *   (409) ditangani oleh UI lewat `error_code`.
 * - Header `Idempotency-Key` ikut pada setiap percobaan langsung agar retry aman.
 */

export interface OfflineMutationInput {
    method: QueueMethod;
    url: string;
    body?: unknown;
    /** Versi yang dilihat klien (`updated_at`), dikirim sebagai `expected_updated_at` bila ada. */
    expectedUpdatedAt?: string | null;
}

export type OfflineMutationResult<T> =
    | { queued: false; data: T }
    | { queued: true; clientMutationId: string };

export interface OfflineQueueStatus {
    pending: number;
    syncing: number;
    conflict: number;
    failed: number;
    lastEvent: ReplayEvent | null;
    records: QueueRecord[];
}

function isNetworkError(error: unknown): boolean {
    return (
        isAxiosError(error) &&
        (error.response === undefined || error.response === null)
    );
}

function withExpectedVersion(
    body: unknown,
    expectedUpdatedAt: string | null | undefined,
): unknown {
    if (!expectedUpdatedAt) {
        return body;
    }

    if (body !== null && typeof body === 'object' && !Array.isArray(body)) {
        return {
            ...(body as Record<string, unknown>),
            expected_updated_at: expectedUpdatedAt,
        };
    }

    return body;
}

export function useOfflineMutation<T = unknown>() {
    const queryClient = useQueryClient();

    const mutation = useMutation<
        OfflineMutationResult<T>,
        unknown,
        OfflineMutationInput
    >({
        mutationFn: async (input) => {
            const clientMutationId = ulid();
            const body = withExpectedVersion(
                input.body,
                input.expectedUpdatedAt,
            );

            try {
                const response = await axiosInstance.request<T>({
                    method: input.method,
                    url: input.url,
                    data: body,
                    headers: { [IDEMPOTENCY_HEADER]: clientMutationId },
                });

                return { queued: false, data: response.data };
            } catch (error) {
                if (!isNetworkError(error)) {
                    throw error;
                }

                await enqueueMutation({
                    clientMutationId,
                    method: input.method,
                    url: input.url,
                    body,
                });
                incrementTelemetry('enqueued');

                return { queued: true, clientMutationId };
            }
        },
        onSuccess: () => {
            void queryClient.invalidateQueries();
        },
    });

    return mutation;
}

/** Status antrean untuk UI (badge/banner). Diperbarui saat replay mengirim event. */
export function useOfflineQueueStatus(): OfflineQueueStatus {
    const [status, setStatus] = useState<OfflineQueueStatus>({
        pending: 0,
        syncing: 0,
        conflict: 0,
        failed: 0,
        lastEvent: null,
        records: [],
    });

    useEffect(() => {
        let active = true;

        const refresh = async (lastEvent: ReplayEvent | null) => {
            const records: QueueRecord[] = await listQueueRecords();
            if (!active) {
                return;
            }
            const counts = summarizeSync(records, readOnline());
            setStatus({
                pending: counts.pending,
                syncing: counts.syncing,
                conflict: counts.conflict,
                failed: counts.failed,
                lastEvent,
                records,
            });
        };

        void refresh(null);
        const unsubscribe = subscribeReplay((event) => {
            if (event.type === 'flush-end') {
                void refresh(event);
            }
        });
        const onConnectivity = () => void refresh(null);
        window.addEventListener('online', onConnectivity);
        window.addEventListener('offline', onConnectivity);

        return () => {
            active = false;
            unsubscribe();
            window.removeEventListener('online', onConnectivity);
            window.removeEventListener('offline', onConnectivity);
        };
    }, []);

    return status;
}

function readOnline(): boolean {
    return typeof navigator === 'undefined' ? true : navigator.onLine;
}

export function useOfflineQueueActions() {
    const queryClient = useQueryClient();

    const retry = useCallback(async (clientMutationId: string) => {
        await retryNow(clientMutationId);
        void flushQueue(sendQueuedItemOverHttp).catch(() => undefined);
    }, []);

    const discard = useCallback(
        async (clientMutationId: string) => {
            const removed = await discardRecord(clientMutationId);
            if (removed) {
                void queryClient.invalidateQueries();
            }

            return removed;
        },
        [queryClient],
    );

    return { retry, discard };
}
