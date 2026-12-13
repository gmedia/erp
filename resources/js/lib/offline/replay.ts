/**
 * Pengirim ulang antrean offline (T5C2-PR1, #1368).
 *
 * Pemicu flush: event `online`, saat aplikasi mulai (`startReplayScheduler`), dan interval.
 * Setiap request membawa header `Idempotency-Key` = clientMutationId sehingga pengiriman ulang
 * tidak pernah menjalankan mutasi dua kali di server (lihat EnsureIdempotentMutation).
 *
 * Pemetaan hasil:
 * - 2xx                 -> synced (record dihapus).
 * - 409                 -> conflict (payload dipertahankan, tidak di-retry otomatis).
 * - 4xx lainnya        -> failed (tidak di-retry tanpa intervensi).
 * - jaringan / 5xx / 429 -> pending dengan backoff (markRetryable).
 *
 * Sender diinjeksi agar modul ini bisa diuji tanpa axios; produksi memakai `axios` di bawah.
 */

import {
    isDue,
    listQueueRecords,
    markRetryable,
    removeQueueRecord,
    restoreQueue,
    toQueueItem,
    updateQueueRecord,
    type QueueItem,
    type QueueRecord,
} from './queue';
import { incrementTelemetry } from './telemetry';

export const IDEMPOTENCY_HEADER = 'Idempotency-Key';

export interface SendResult {
    status: number;
    errorCode?: string | null;
    message?: string | null;
}

/** Pengirim HTTP. Harus melempar hanya untuk galat jaringan (tanpa respons). */
export type MutationSender = (item: QueueItem) => Promise<SendResult>;

export type ReplayEvent =
    | { type: 'flush-start'; pending: number }
    | { type: 'synced'; clientMutationId: string }
    | { type: 'conflict'; clientMutationId: string; errorCode: string | null }
    | {
          type: 'failed';
          clientMutationId: string;
          status: number;
          errorCode: string | null;
      }
    | {
          type: 'retry-scheduled';
          clientMutationId: string;
          nextAttemptAt: number;
      }
    | { type: 'flush-end' };

type Listener = (event: ReplayEvent) => void;

const listeners = new Set<Listener>();

export function subscribeReplay(listener: Listener): () => void {
    listeners.add(listener);

    return () => {
        listeners.delete(listener);
    };
}

function countTelemetry(event: ReplayEvent): void {
    switch (event.type) {
        case 'synced':
            incrementTelemetry('synced');
            break;
        case 'conflict':
            incrementTelemetry('conflicts');
            break;
        case 'failed':
            incrementTelemetry('failed');
            break;
        case 'retry-scheduled':
            incrementTelemetry('retries');
            break;
        default:
            break;
    }
}

function emit(event: ReplayEvent): void {
    countTelemetry(event);
    listeners.forEach((listener) => {
        try {
            listener(event);
        } catch {
            // Listener UI tidak boleh menggagalkan antrean.
        }
    });
}

let flushing: Promise<void> | null = null;

/** Klasifikasi status HTTP ke tindakan antrean. Dipakai dan diuji terpisah. */
export function classifyStatus(
    status: number,
): 'synced' | 'conflict' | 'failed' | 'retry' {
    if (status >= 200 && status < 300) {
        return 'synced';
    }
    if (status === 409) {
        return 'conflict';
    }
    if (status === 429 || status >= 500) {
        return 'retry';
    }

    return 'failed';
}

/**
 * Kirim semua record yang jatuh tempo. Serial (satu per satu) agar urutan mutasi terjaga dan
 * beban ke server kecil. Panggilan berulang saat flush berjalan digabung ke flush yang sama.
 */
export async function flushQueue(
    send: MutationSender,
    now: number = Date.now(),
): Promise<void> {
    if (flushing) {
        return flushing;
    }

    flushing = runFlush(send, now).finally(() => {
        flushing = null;
    });

    return flushing;
}

async function runFlush(send: MutationSender, now: number): Promise<void> {
    await restoreQueue();
    // `syncing` yang tertinggal berarti tab ditutup di tengah pengiriman. Aman dikirim ulang karena
    // setiap percobaan membawa Idempotency-Key yang sama (server tidak mengeksekusi dua kali).
    await recoverStaleSyncing(now);

    const records = await listQueueRecords();
    const due = records.filter((record) => isDue(record, now));

    emit({ type: 'flush-start', pending: due.length });

    for (const record of due) {
        await sendOne(record, send, now);
    }

    emit({ type: 'flush-end' });
}

/**
 * Kembalikan record `syncing` yatim ke `pending` (segera jatuh tempo). Dipanggil di awal setiap flush,
 * karena flush tidak mungkin berjalan bersamaan dengan dirinya sendiri (lihat `flushing`).
 */
async function recoverStaleSyncing(now: number): Promise<void> {
    const records = await listQueueRecords();
    for (const id of staleSyncingIds(records)) {
        await updateQueueRecord(
            id,
            { status: 'pending', nextAttemptAt: now },
            now,
        );
    }
}

// Dipisah agar aturan recovery dapat diuji tanpa IndexedDB.
export function staleSyncingIds(records: readonly QueueRecord[]): string[] {
    return records
        .filter((record) => record.status === 'syncing')
        .map((record) => record.clientMutationId);
}

async function sendOne(
    record: QueueRecord,
    send: MutationSender,
    now: number,
): Promise<void> {
    await updateQueueRecord(
        record.clientMutationId,
        { status: 'syncing' },
        now,
    );

    let item: QueueItem;
    try {
        item = await toQueueItem(record);
    } catch {
        // Dekripsi gagal (kunci hilang/berubah): tidak bisa dikirim ulang, jadikan failed.
        await updateQueueRecord(record.clientMutationId, {
            status: 'failed',
            lastError: 'decrypt_failed',
            lastErrorCode: null,
        });
        emit({
            type: 'failed',
            clientMutationId: record.clientMutationId,
            status: 0,
            errorCode: null,
        });

        return;
    }

    let result: SendResult;
    try {
        result = await send(item);
    } catch {
        // Galat jaringan: tidak ada respons; jadwalkan retry dengan backoff.
        await scheduleRetry(record.clientMutationId, 'network_error', now);

        return;
    }

    const outcome = classifyStatus(result.status);

    if (outcome === 'synced') {
        await removeQueueRecord(record.clientMutationId);
        emit({ type: 'synced', clientMutationId: record.clientMutationId });

        return;
    }

    if (outcome === 'conflict') {
        await updateQueueRecord(record.clientMutationId, {
            status: 'conflict',
            lastError: `http_${result.status}`,
            lastErrorCode: result.errorCode ?? null,
        });
        emit({
            type: 'conflict',
            clientMutationId: record.clientMutationId,
            errorCode: result.errorCode ?? null,
        });

        return;
    }

    if (outcome === 'retry') {
        await scheduleRetry(
            record.clientMutationId,
            `http_${result.status}`,
            now,
        );

        return;
    }

    // Hanya kode stabil + status: pesan mentah server dan URL tidak disimpan di penyimpanan lokal.
    await updateQueueRecord(record.clientMutationId, {
        status: 'failed',
        lastError: `http_${result.status}`,
        lastErrorCode: result.errorCode ?? null,
    });
    emit({
        type: 'failed',
        clientMutationId: record.clientMutationId,
        status: result.status,
        errorCode: result.errorCode ?? null,
    });
}

async function scheduleRetry(
    clientMutationId: string,
    error: string,
    now: number,
): Promise<void> {
    const updated = await markRetryable(clientMutationId, error, now);
    if (!updated) {
        return;
    }

    if (updated.status === 'failed') {
        emit({ type: 'failed', clientMutationId, status: 0, errorCode: null });

        return;
    }

    emit({
        type: 'retry-scheduled',
        clientMutationId,
        nextAttemptAt: updated.nextAttemptAt,
    });
}

export interface ReplaySchedulerOptions {
    send: MutationSender;
    intervalMs?: number;
    /** Target event; default `window`. Diinjeksi agar bisa diuji di Node. */
    target?: EventTarget;
    documentTarget?: EventTarget;
    subscribeAppState?: (onChange: (isActive: boolean) => void) => () => void;
}

export const DEFAULT_FLUSH_INTERVAL_MS = 60_000;

export function startReplayScheduler(
    options: ReplaySchedulerOptions,
): () => void {
    const target =
        options.target ?? (typeof window !== 'undefined' ? window : undefined);
    const documentTarget =
        options.documentTarget ??
        (typeof document !== 'undefined' ? document : undefined);
    const intervalMs = options.intervalMs ?? DEFAULT_FLUSH_INTERVAL_MS;

    const trigger = () => {
        void flushQueue(options.send).catch(() => {
            // Galat storage tidak boleh menjatuhkan aplikasi; percobaan berikutnya akan mencoba lagi.
        });
    };

    const onVisibility = () => {
        if (documentTarget && 'visibilityState' in documentTarget) {
            const doc = documentTarget as Document;
            if (doc.visibilityState === 'hidden') {
                trigger();
            }
        }
    };

    target?.addEventListener('online', trigger);
    target?.addEventListener('pagehide', trigger);
    target?.addEventListener('beforeunload', trigger);
    documentTarget?.addEventListener('visibilitychange', onVisibility);
    const unsubscribeAppState = options.subscribeAppState?.((isActive) => {
        if (!isActive) {
            trigger();
        }
    });
    const timer = setInterval(trigger, intervalMs);
    trigger();

    return () => {
        target?.removeEventListener('online', trigger);
        target?.removeEventListener('pagehide', trigger);
        target?.removeEventListener('beforeunload', trigger);
        documentTarget?.removeEventListener('visibilitychange', onVisibility);
        unsubscribeAppState?.();
        clearInterval(timer);
    };
}
