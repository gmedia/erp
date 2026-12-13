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

import { getOfflineNamespace } from './db';
import { orderOperations, type OfflineOperationKey } from './operations';
import {
    isDue,
    listQueueRecords,
    markRetryable,
    removeQueueRecord,
    toQueueItem,
    updateQueueRecord,
    type QueueItem,
    type QueueRecord,
} from './queue';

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

function emit(event: ReplayEvent): void {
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

    const activeUserId = getOfflineNamespace()?.userId ?? null;
    flushing = runFlush(send, now, activeUserId).finally(() => {
        flushing = null;
    });

    return flushing;
}

// Security: a null owner (legacy record) is treated as foreign whenever a user is active.
export function isForeignOwner(
    record: Pick<QueueRecord, 'ownerUserId'>,
    activeUserId: number | null,
): boolean {
    if (activeUserId === null) {
        return false;
    }

    return record.ownerUserId !== activeUserId;
}

async function runFlush(
    send: MutationSender,
    now: number,
    activeUserId: number | null,
): Promise<void> {
    // `syncing` yang tertinggal berarti tab ditutup di tengah pengiriman. Aman dikirim ulang karena
    // setiap percobaan membawa Idempotency-Key yang sama (server tidak mengeksekusi dua kali).
    await recoverStaleSyncing(now);

    const records = await listQueueRecords();
    const foreign = records.filter((record) =>
        isForeignOwner(record, activeUserId),
    );
    for (const record of foreign) {
        await updateQueueRecord(
            record.clientMutationId,
            {
                status: 'failed',
                lastError: 'user_mismatch',
                lastErrorCode: null,
            },
            now,
        );
        emit({
            type: 'failed',
            clientMutationId: record.clientMutationId,
            status: 0,
            errorCode: 'user_mismatch',
        });
    }
    const due = planDueRecords(
        records.filter((record) => !isForeignOwner(record, activeUserId)),
        now,
    );

    emit({ type: 'flush-start', pending: due.length });

    for (const record of due) {
        await sendOne(record, send, now);
    }

    emit({ type: 'flush-end' });
}

// Dependensi per dokumen: predecessor yang gagal/konflik/sedang backoff menahan seluruh dependennya,
// sehingga submit tidak pernah dikirim mendahului hitungan yang belum sampai ke server.
export function planDueRecords(
    records: readonly QueueRecord[],
    now: number,
): QueueRecord[] {
    const blockedEntities = new Set<string>();
    for (const record of records) {
        if (record.entityKey && isBlockingStatus(record, now)) {
            blockedEntities.add(record.entityKey);
        }
    }

    const dueByEntity = new Map<string, QueueRecord[]>();
    const standalone: QueueRecord[] = [];
    for (const record of records) {
        if (!isDue(record, now)) {
            continue;
        }
        if (record.entityKey === null || record.operation === null) {
            standalone.push(record);
            continue;
        }
        if (blockedEntities.has(record.entityKey)) {
            continue;
        }
        const bucket = dueByEntity.get(record.entityKey) ?? [];
        bucket.push(record);
        dueByEntity.set(record.entityKey, bucket);
    }

    const ordered: QueueRecord[] = [];
    for (const bucket of dueByEntity.values()) {
        ordered.push(...orderRecordsByOperation(bucket));
    }

    return [...standalone, ...ordered].sort(
        (a, b) => a.createdAt - b.createdAt,
    );
}

function isBlockingStatus(record: QueueRecord, now: number): boolean {
    if (record.status === 'failed' || record.status === 'conflict') {
        return true;
    }

    return (
        record.status === 'pending' &&
        record.nextAttemptAt > now &&
        record.attempts > 0
    );
}

function orderRecordsByOperation(
    records: readonly QueueRecord[],
): QueueRecord[] {
    const keyed = records.map((record) => ({
        key: record.operation as OfflineOperationKey,
        record,
    }));

    return orderOperations(keyed).map((entry) => entry.record);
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
}

export const DEFAULT_FLUSH_INTERVAL_MS = 60_000;

/**
 * Pasang pemicu flush: event `online`, sekali saat mulai, dan interval berkala.
 * Mengembalikan fungsi berhenti yang melepas semua listener dan timer.
 */
export function startReplayScheduler(
    options: ReplaySchedulerOptions,
): () => void {
    const target =
        options.target ?? (typeof window !== 'undefined' ? window : undefined);
    const intervalMs = options.intervalMs ?? DEFAULT_FLUSH_INTERVAL_MS;

    const trigger = () => {
        void flushQueue(options.send).catch(() => {
            // Galat storage tidak boleh menjatuhkan aplikasi; percobaan berikutnya akan mencoba lagi.
        });
    };

    target?.addEventListener('online', trigger);
    const timer = setInterval(trigger, intervalMs);
    trigger();

    return () => {
        target?.removeEventListener('online', trigger);
        clearInterval(timer);
    };
}
