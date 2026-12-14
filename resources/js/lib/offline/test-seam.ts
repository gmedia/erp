/**
 * SEAM UJI E2E SAJA (T5C2-PR7, #1371). Bukan perilaku produk.
 *
 * Memasang `window.__erpOffline` agar spec Playwright bisa mengantrekan mutasi lewat jalur
 * offline yang SAMA dengan aplikasi (queue.ts `enqueueMutation`, replay.ts `flushQueue`,
 * pengirim produksi `axiosMutationSender` di bootstrap.ts). Tidak ada logika antrean duplikat
 * di sini: setiap metode hanya meneruskan ke fungsi produksi.
 *
 * Gating (dikunci saat build oleh Vite, sehingga cabang produksi menjadi dead code):
 * - Aktif bila `import.meta.env.DEV` (dev server) ATAU `import.meta.env.VITE_E2E === '1'`
 *   (build khusus E2E: `VITE_E2E=1 npm run build`).
 * - Build produksi biasa (`npm run build` tanpa VITE_E2E) TIDAK memasang apa pun dan string
 *   `__erpOffline` tidak muncul di bundle. Diverifikasi di PR handoff.
 *
 * Jangan memanggil dari kode produk. Hanya `installOfflineTestSeam` (dipanggil dari bootstrap
 * aplikasi) yang memasangnya.
 */

import { axiosMutationSender } from './bootstrap';
import {
    enqueueMutation,
    listQueueRecords,
    toQueueItem,
    type EnqueueInput,
    type QueueRecord,
} from './queue';
import { flushQueue } from './replay';
import { ulid } from './ulid';

export interface OfflineTestSeam {
    /** Sama dengan jalur galat jaringan di `useOfflineMutation`: masuk antrean dengan id baru. */
    enqueue(
        operation: Omit<EnqueueInput, 'clientMutationId'> & {
            clientMutationId?: string;
        },
    ): Promise<QueueRecord>;
    /** Jalankan replay yang sama dengan scheduler produksi. */
    flush(): Promise<void>;
    /** Ringkasan antrean (body didekripsi oleh `toQueueItem`, tidak pernah dicetak mentah). */
    snapshot(): Promise<
        Array<{
            clientMutationId: string;
            status: QueueRecord['status'];
            attempts: number;
            lastErrorCode: string | null;
            url: string;
            method: QueueRecord['method'];
        }>
    >;
}

declare global {
    interface Window {
        __erpOffline?: OfflineTestSeam;
    }
}

export function createOfflineTestSeam(): OfflineTestSeam {
    return {
        async enqueue(operation) {
            return enqueueMutation({
                ...operation,
                clientMutationId: operation.clientMutationId ?? ulid(),
            });
        },
        async flush() {
            await flushQueue(axiosMutationSender);
        },
        async snapshot() {
            const records = await listQueueRecords();
            const items = await Promise.all(
                records.map((record) => toQueueItem(record)),
            );

            return items.map((item) => ({
                clientMutationId: item.clientMutationId,
                status: item.status,
                attempts: item.attempts,
                lastErrorCode: item.lastErrorCode,
                url: item.url,
                method: item.method,
            }));
        },
    };
}

/**
 * Pasang seam hanya pada build dev/E2E. Di build produksi, kondisi ini konstan `false` sehingga
 * Vite/Rollup menghapus seluruh cabang beserta `createOfflineTestSeam`.
 */
export function installOfflineTestSeam(): void {
    if (import.meta.env.DEV || import.meta.env.VITE_E2E === '1') {
        window.__erpOffline = createOfflineTestSeam();
    }
}
