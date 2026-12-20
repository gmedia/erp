'use client';

import axiosInstance from '@/lib/axios';
import { getOfflineNamespace } from '@/lib/offline/db';
import {
    discardRecord,
    enqueueMutation,
    listQueueRecords,
    retryNow,
    type QueueMethod,
    type QueueRecord,
} from '@/lib/offline/queue';
import {
    IDEMPOTENCY_HEADER,
    subscribeReplay,
    type ReplayEvent,
} from '@/lib/offline/replay';
import {
    isOfflineNamespaceMissingError,
    isSameOfflineNamespace,
    subscribeOfflineNamespaceChanged,
} from '@/lib/offline/session';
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
    offline?: boolean;
}

export type OfflineMutationResult<T> =
    { queued: false; data: T } | { queued: true; clientMutationId: string };

export interface OfflineQueueStatus {
    pending: number;
    conflict: number;
    failed: number;
    records: QueueRecord[];
    lastEvent: ReplayEvent | null;
}

export const OFFLINE_QUEUE_CHANGED_EVENT = 'erp:offline-queue-changed';

const EMPTY_QUEUE_STATUS: OfflineQueueStatus = {
    pending: 0,
    conflict: 0,
    failed: 0,
    records: [],
    lastEvent: null,
};

export function notifyOfflineQueueChanged(): void {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event(OFFLINE_QUEUE_CHANGED_EVENT));
    }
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
                notifyOfflineQueueChanged();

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
    const [status, setStatus] =
        useState<OfflineQueueStatus>(EMPTY_QUEUE_STATUS);

    useEffect(() => {
        let active = true;
        let requestSeq = 0;

        const refresh = (lastEvent: ReplayEvent | null) => {
            const seq = ++requestSeq;
            const ns = getOfflineNamespace();
            if (!ns) {
                if (active) {
                    setStatus(EMPTY_QUEUE_STATUS);
                }
                return;
            }

            void listQueueRecords()
                .then((records) => {
                    if (
                        !active ||
                        seq !== requestSeq ||
                        !isSameOfflineNamespace(getOfflineNamespace(), ns)
                    ) {
                        return;
                    }
                    setStatus({
                        pending: records.filter(
                            (r) =>
                                r.status === 'pending' ||
                                r.status === 'syncing',
                        ).length,
                        conflict: records.filter((r) => r.status === 'conflict')
                            .length,
                        failed: records.filter((r) => r.status === 'failed')
                            .length,
                        records,
                        lastEvent,
                    });
                })
                .catch((error: unknown) => {
                    if (!active || seq !== requestSeq) {
                        return;
                    }
                    if (isOfflineNamespaceMissingError(error)) {
                        setStatus(EMPTY_QUEUE_STATUS);
                        return;
                    }
                    console.warn('Failed to read offline queue status', error);
                });
        };

        refresh(null);
        const unsubscribe = subscribeReplay((event) => {
            if (event.type === 'flush-end') {
                refresh(event);
            }
        });
        const onQueueChanged = () => refresh(null);
        window.addEventListener(OFFLINE_QUEUE_CHANGED_EVENT, onQueueChanged);
        const unsubscribeNamespace = subscribeOfflineNamespaceChanged(() =>
            refresh(null),
        );

        return () => {
            active = false;
            unsubscribe();
            window.removeEventListener(
                OFFLINE_QUEUE_CHANGED_EVENT,
                onQueueChanged,
            );
            unsubscribeNamespace();
        };
    }, []);

    return status;
}

// Retry/discard hanya berlaku untuk failed/conflict (dijaga di queue.ts).
export function useOfflineQueueActions() {
    const retry = useCallback(async (clientMutationId: string) => {
        const next = await retryNow(clientMutationId);
        notifyOfflineQueueChanged();

        return next;
    }, []);

    const discard = useCallback(async (clientMutationId: string) => {
        const removed = await discardRecord(clientMutationId);
        notifyOfflineQueueChanged();

        return removed;
    }, []);

    return { retry, discard };
}
