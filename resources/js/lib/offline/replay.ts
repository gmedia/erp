/**
 * Pengirim ulang antrean offline (T5C2-PR1, #1368).
 *
 * Pemicu flush: event `online`, saat aplikasi mulai (`startReplayScheduler`), dan interval.
 * Setiap request membawa header `Idempotency-Key` = clientMutationId sehingga pengiriman ulang
 * tidak pernah menjalankan mutasi dua kali di server (lihat EnsureIdempotentMutation).
 *
 * Pemetaan hasil:
 * - 2xx                              -> synced (record dihapus).
 * - 409 stale_record.conflict        -> conflict (payload dipertahankan, tidak di-retry otomatis).
 * - 409 idempotency.in_progress      -> retry dengan backoff (pemilik lain masih mengirim).
 * - 401                              -> auth_required: flush dijeda, record kembali pending, dan
 *                                       dikirim ulang setelah login ulang (`resumeAfterAuth`).
 * - 4xx lainnya                      -> failed (tidak di-retry tanpa intervensi).
 * - jaringan / 5xx / 429             -> pending dengan backoff (markRetryable).
 *
 * Sender diinjeksi agar modul ini bisa diuji tanpa axios; produksi memakai `axios` di bawah.
 */

import {
    isDue,
    isStaleSyncing,
    listQueueRecords,
    markRetryable,
    removeQueueRecord,
    toQueueItem,
    updateQueueRecord,
    type QueueItem,
    type QueueRecord,
} from './queue';

export const IDEMPOTENCY_HEADER = 'Idempotency-Key';

export const IDEMPOTENCY_IN_PROGRESS = 'idempotency.in_progress';

export const STALE_RECORD_CONFLICT = 'stale_record.conflict';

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
    | { type: 'auth-required' }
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

export type ReplayOutcome = 'synced' | 'conflict' | 'failed' | 'retry' | 'auth';

/** Klasifikasi status HTTP ke tindakan antrean. Dipakai dan diuji terpisah. */
export function classifyStatus(status: number): ReplayOutcome {
    if (status >= 200 && status < 300) {
        return 'synced';
    }
    if (status === 401) {
        return 'auth';
    }
    if (status === 409) {
        return 'conflict';
    }
    if (status === 429 || status >= 500) {
        return 'retry';
    }

    return 'failed';
}

export function classifyResult(result: SendResult): ReplayOutcome {
    if (result.status === 409 && result.errorCode === IDEMPOTENCY_IN_PROGRESS) {
        return 'retry';
    }

    return classifyStatus(result.status);
}

/**
 * Kirim semua record yang jatuh tempo. Serial (satu per satu) agar urutan mutasi terjaga dan
 * beban ke server kecil. Panggilan berulang saat flush berjalan digabung ke flush yang sama.
 */
let authPaused = false;

export function isAuthPaused(): boolean {
    return authPaused;
}

export function resumeAfterAuth(): void {
    authPaused = false;
}

export async function flushQueue(
    send: MutationSender,
    now: number = Date.now(),
): Promise<void> {
    if (authPaused) {
        return;
    }

    if (flushing) {
        return flushing;
    }

    flushing = runFlush(send, now).finally(() => {
        flushing = null;
    });

    return flushing;
}

async function runFlush(send: MutationSender, now: number): Promise<void> {
    await recoverStaleSyncing(now);

    const records = await listQueueRecords();
    const due = records.filter((record) => isDue(record, now));

    emit({ type: 'flush-start', pending: due.length });

    for (const record of due) {
        const keepGoing = await sendOne(record, send, now);
        if (!keepGoing) {
            break;
        }
    }

    emit({ type: 'flush-end' });
}

async function recoverStaleSyncing(now: number): Promise<void> {
    const records = await listQueueRecords();
    for (const record of records) {
        if (!isStaleSyncing(record, now)) {
            continue;
        }

        await updateQueueRecord(
            record.clientMutationId,
            { status: 'pending', nextAttemptAt: now, syncingAt: null },
            now,
        );
    }
}

export function staleSyncingIds(
    records: readonly QueueRecord[],
    now: number,
): string[] {
    return records
        .filter((record) => isStaleSyncing(record, now))
        .map((record) => record.clientMutationId);
}

async function sendOne(
    record: QueueRecord,
    send: MutationSender,
    now: number,
): Promise<boolean> {
    await updateQueueRecord(
        record.clientMutationId,
        { status: 'syncing', syncingAt: now },
        now,
    );

    let item: QueueItem;
    try {
        item = await toQueueItem(record);
    } catch {
        // Dekripsi gagal (kunci hilang/berubah): tidak bisa dikirim ulang, jadikan failed.
        await updateQueueRecord(record.clientMutationId, {
            status: 'failed',
            syncingAt: null,
            lastError: 'decrypt_failed',
            lastErrorCode: null,
        });
        emit({
            type: 'failed',
            clientMutationId: record.clientMutationId,
            status: 0,
            errorCode: null,
        });

        return true;
    }

    let result: SendResult;
    try {
        result = await send(item);
    } catch {
        await scheduleRetry(record.clientMutationId, 'network_error', now);

        return true;
    }

    const outcome = classifyResult(result);

    if (outcome === 'synced') {
        await removeQueueRecord(record.clientMutationId);
        emit({ type: 'synced', clientMutationId: record.clientMutationId });

        return true;
    }

    if (outcome === 'auth') {
        authPaused = true;
        await updateQueueRecord(record.clientMutationId, {
            status: 'pending',
            syncingAt: null,
            nextAttemptAt: now,
            lastError: 'http_401',
            lastErrorCode: result.errorCode ?? null,
        });
        emit({ type: 'auth-required' });

        return false;
    }

    if (outcome === 'conflict') {
        await updateQueueRecord(record.clientMutationId, {
            status: 'conflict',
            syncingAt: null,
            lastError: `http_${result.status}`,
            lastErrorCode: result.errorCode ?? null,
        });
        emit({
            type: 'conflict',
            clientMutationId: record.clientMutationId,
            errorCode: result.errorCode ?? null,
        });

        return true;
    }

    if (outcome === 'retry') {
        await scheduleRetry(
            record.clientMutationId,
            `http_${result.status}`,
            now,
        );

        return true;
    }

    // Hanya kode stabil + status: pesan mentah server dan URL tidak disimpan di penyimpanan lokal.
    await updateQueueRecord(record.clientMutationId, {
        status: 'failed',
        syncingAt: null,
        lastError: `http_${result.status}`,
        lastErrorCode: result.errorCode ?? null,
    });
    emit({
        type: 'failed',
        clientMutationId: record.clientMutationId,
        status: result.status,
        errorCode: result.errorCode ?? null,
    });

    return true;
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
