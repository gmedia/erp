'use client';

import {
    useOfflineMutation,
    type OfflineMutationResult,
} from '@/hooks/useOfflineMutation';
import {
    buildOperationUrl,
    OFFLINE_OPERATIONS,
    resolveOperationRoute,
    type OfflineOperationKey,
} from '@/lib/offline/operations';
import { useCallback, useEffect, useState } from 'react';

export class OfflineOperationBlockedError extends Error {
    readonly operation: OfflineOperationKey;

    constructor(operation: OfflineOperationKey) {
        super(
            OFFLINE_OPERATIONS[operation].reasonIfOnlineOnly ??
                'offline_blocked',
        );
        this.name = 'OfflineOperationBlockedError';
        this.operation = operation;
    }
}

export interface RunOfflineOperationInput {
    operation: OfflineOperationKey;
    /** `ulid`/id dokumen; tidak wajib untuk operasi koleksi seperti `fieldSales.checkIn`. */
    documentId?: number | string | null;
    body?: unknown;
    /** `updated_at` yang terakhir dilihat klien (bila ada). */
    expectedUpdatedAt?: string | null;
}

function readOnline(): boolean {
    return typeof navigator === 'undefined' ? true : navigator.onLine;
}

/**
 * Jalankan satu operasi offline (stocktake/GR T5C2-PR2 #1369; kunjungan Field Sales
 * T5C2-PR2b #1381) lewat jalur yang tepat:
 * - online  -> kirim langsung (PR1 `useOfflineMutation`, membawa header Idempotency-Key).
 * - offline + operasi boleh diantrekan -> masuk antrean (PR1), hasil `queued: true`.
 * - offline + operasi online-only (posting GR) -> lempar `OfflineOperationBlockedError` tanpa
 *   mengantre, sehingga posting tidak pernah dijalankan terhadap data basi.
 */
export function useOfflineOperation<T = unknown>() {
    const mutation = useOfflineMutation<T>();
    const [isOnline, setIsOnline] = useState<boolean>(readOnline);

    useEffect(() => {
        const sync = () => setIsOnline(readOnline());

        window.addEventListener('online', sync);
        window.addEventListener('offline', sync);

        return () => {
            window.removeEventListener('online', sync);
            window.removeEventListener('offline', sync);
        };
    }, []);

    const run = useCallback(
        async (
            input: RunOfflineOperationInput,
        ): Promise<OfflineMutationResult<T>> => {
            const descriptor = OFFLINE_OPERATIONS[input.operation];
            const route = resolveOperationRoute(input.operation, readOnline());

            if (route === 'blocked') {
                throw new OfflineOperationBlockedError(input.operation);
            }

            return mutation.mutateAsync({
                method: descriptor.method,
                url: buildOperationUrl(input.operation, input.documentId),
                body: input.body,
                expectedUpdatedAt: input.expectedUpdatedAt ?? null,
                offline: descriptor.offline,
            });
        },
        [mutation],
    );

    return { run, isOnline, isPending: mutation.isPending };
}
