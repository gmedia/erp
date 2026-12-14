/**
 * Antrean mutasi offline (T5C2-PR1, #1368).
 *
 * - Persisten: record disimpan di IndexedDB store `queue`, bertahan setelah reload.
 * - Terenkripsi: hanya `body` yang dienkripsi (crypto.ts). Metadata (status, attempts, endpoint)
 *   tetap plaintext agar scheduler bisa memutuskan tanpa mendekripsi.
 * - Idempoten: `clientMutationId` (ULID) adalah kunci dedupe; enqueue ulang dengan id sama
 *   tidak menduplikasi record.
 * - Status: pending | syncing | synced | conflict | failed.
 *   - pending  : menunggu dikirim (atau menunggu backoff `nextAttemptAt`).
 *   - syncing  : sedang dikirim oleh replay.
 *   - synced   : server menerima (2xx); record dipertahankan sebentar lalu boleh dibersihkan.
 *   - conflict : server 409 `stale_record.conflict` atau sejenis; payload DIPERTAHANKAN untuk
 *                resolusi manual, tidak di-retry otomatis.
 *   - failed   : 4xx non-konflik (validasi/izin); tidak di-retry tanpa intervensi.
 * - Backoff: eksponensial, dibatasi `MAX_BACKOFF_MS`, hanya untuk galat jaringan/5xx.
 */

import {
    decryptPayload,
    encryptPayload,
    type EncryptedPayload,
} from './crypto';
import {
    QUARANTINE_STORE,
    QUEUE_STORE,
    deleteRecord,
    getAllRecords,
    getRecord,
    putRecord,
} from './db';
import {
    sealRecord,
    verifyStoredRecord,
    type IntegrityFailureReason,
} from './integrity';

export type QueueStatus =
    | 'pending'
    | 'syncing'
    | 'synced'
    | 'conflict'
    | 'failed';

export type QueueMethod = 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface QueueRecord {
    clientMutationId: string;
    method: QueueMethod;
    url: string;
    status: QueueStatus;
    attempts: number;
    nextAttemptAt: number;
    createdAt: number;
    updatedAt: number;
    lastError: string | null;
    /** Kode galat stabil dari backend (`error_code`), bila ada. */
    lastErrorCode: string | null;
    syncingAt: number | null;
    /** Body terenkripsi; null untuk method tanpa body. */
    body: EncryptedPayload | null;
}

/** Hasil dekripsi untuk UI/replay; tidak pernah disimpan dalam bentuk ini. */
export interface QueueItem extends Omit<QueueRecord, 'body'> {
    body: unknown;
}

export const MAX_BACKOFF_MS = 5 * 60 * 1000;
export const BASE_BACKOFF_MS = 2000;
export const MAX_ATTEMPTS = 8;

/** Hitung jeda backoff untuk percobaan ke-`attempts` (1-based): 2s, 4s, 8s, ... dibatasi maks. */
export function backoffDelayMs(attempts: number): number {
    const exponent = Math.max(0, attempts - 1);
    return Math.min(BASE_BACKOFF_MS * 2 ** exponent, MAX_BACKOFF_MS);
}

export interface EnqueueInput {
    clientMutationId: string;
    method: QueueMethod;
    url: string;
    body?: unknown;
    now?: number;
}

/**
 * Tambah mutasi ke antrean. Dedupe: bila `clientMutationId` sudah ada, record lama dikembalikan
 * dan tidak ditimpa (mutasi tidak boleh dikirim dua kali dengan payload berbeda).
 */
export async function enqueueMutation(
    input: EnqueueInput,
): Promise<QueueRecord> {
    const existing = await getRecord<QueueRecord>(
        QUEUE_STORE,
        input.clientMutationId,
    );
    if (existing) {
        return existing;
    }

    const now = input.now ?? Date.now();
    const body =
        input.body === undefined || input.body === null
            ? null
            : await encryptPayload(input.body);

    const record: QueueRecord = {
        clientMutationId: input.clientMutationId,
        method: input.method,
        url: input.url,
        status: 'pending',
        attempts: 0,
        nextAttemptAt: now,
        createdAt: now,
        updatedAt: now,
        lastError: null,
        lastErrorCode: null,
        syncingAt: null,
        body,
    };

    await putRecord(QUEUE_STORE, await sealRecord(record));

    return record;
}

export async function getQueueRecord(
    clientMutationId: string,
): Promise<QueueRecord | undefined> {
    return getRecord<QueueRecord>(QUEUE_STORE, clientMutationId);
}

// Record rusak tidak pernah ditampilkan atau dikirim; pemindahannya dilakukan restoreQueue().
export async function listQueueRecords(): Promise<QueueRecord[]> {
    const stored = await getAllRecords<unknown>(QUEUE_STORE);
    const verified: QueueRecord[] = [];
    for (const entry of stored) {
        const verdict = await verifyStoredRecord(entry);
        if (verdict.ok) {
            verified.push(stripSeal(entry));
        }
    }

    return verified.sort((a, b) => a.createdAt - b.createdAt);
}

function stripSeal(entry: unknown): QueueRecord {
    const copy = { ...(entry as Record<string, unknown>) };
    delete copy.checksum;

    return copy as unknown as QueueRecord;
}

export interface RestoreReport {
    restored: number;
    quarantined: number;
    reasons: IntegrityFailureReason[];
}

// Korupsi dipindah ke karantina, tidak dihapus, agar data yang bermasalah tetap bisa diperiksa.
export async function restoreQueue(): Promise<RestoreReport> {
    const stored = await getAllRecords<unknown>(QUEUE_STORE);
    const reasons: IntegrityFailureReason[] = [];
    let restored = 0;

    for (const entry of stored) {
        const verdict = await verifyStoredRecord(entry);
        if (verdict.ok) {
            restored += 1;
            continue;
        }

        reasons.push(verdict.reason);
        await quarantineEntry(entry);
    }

    return { restored, quarantined: reasons.length, reasons };
}

async function quarantineEntry(entry: unknown): Promise<void> {
    const originalId = extractId(entry);
    await putRecord(QUARANTINE_STORE, {
        clientMutationId: originalId ?? crypto.randomUUID(),
        quarantinedAt: Date.now(),
        raw: entry,
    });
    if (originalId) {
        await deleteRecord(QUEUE_STORE, originalId);
    }
}

function extractId(entry: unknown): string | null {
    if (entry === null || typeof entry !== 'object') {
        return null;
    }
    const id = (entry as { clientMutationId?: unknown }).clientMutationId;

    return typeof id === 'string' && id.length > 0 ? id : null;
}

export interface QuarantinedEntry {
    clientMutationId: string;
    quarantinedAt: number;
}

export async function listQuarantined(): Promise<QuarantinedEntry[]> {
    const rows = await getAllRecords<QuarantinedEntry>(QUARANTINE_STORE);

    return rows.map(({ clientMutationId, quarantinedAt }) => ({
        clientMutationId,
        quarantinedAt,
    }));
}

/** Dekripsi body untuk ditampilkan atau dikirim ulang. */
export async function toQueueItem(record: QueueRecord): Promise<QueueItem> {
    const { body, ...rest } = record;

    return {
        ...rest,
        body: body === null ? null : await decryptPayload(body),
    };
}

export async function updateQueueRecord(
    clientMutationId: string,
    patch: Partial<Omit<QueueRecord, 'clientMutationId' | 'createdAt'>>,
    now: number = Date.now(),
): Promise<QueueRecord | undefined> {
    const current = await getRecord<QueueRecord>(QUEUE_STORE, clientMutationId);
    if (!current) {
        return undefined;
    }

    const next: QueueRecord = { ...current, ...patch, updatedAt: now };
    await putRecord(QUEUE_STORE, await sealRecord(next));

    return next;
}

/** Hapus record (mis. setelah synced atau dibuang manual oleh pengguna). */
export async function removeQueueRecord(
    clientMutationId: string,
): Promise<void> {
    await deleteRecord(QUEUE_STORE, clientMutationId);
}

async function loadVerified(
    clientMutationId: string,
): Promise<QueueRecord | undefined> {
    const stored = await getRecord<unknown>(QUEUE_STORE, clientMutationId);
    if (stored === undefined) {
        return undefined;
    }
    const verdict = await verifyStoredRecord(stored);

    return verdict.ok ? stripSeal(stored) : undefined;
}

// Hanya failed/conflict yang boleh diulang manual; attempts direset agar backoff dimulai lagi.
export async function retryNow(
    clientMutationId: string,
    now: number = Date.now(),
): Promise<QueueRecord | undefined> {
    const current = await loadVerified(clientMutationId);
    if (
        !current ||
        (current.status !== 'failed' && current.status !== 'conflict')
    ) {
        return current;
    }

    return updateQueueRecord(
        clientMutationId,
        {
            status: 'pending',
            attempts: 0,
            nextAttemptAt: now,
            lastError: null,
            lastErrorCode: null,
        },
        now,
    );
}

// Record pending/syncing tidak boleh dibuang: mencegah kehilangan data tanpa sengaja.
export async function discardRecord(
    clientMutationId: string,
): Promise<boolean> {
    const current = await loadVerified(clientMutationId);
    if (
        !current ||
        (current.status !== 'failed' && current.status !== 'conflict')
    ) {
        return false;
    }
    await deleteRecord(QUEUE_STORE, clientMutationId);

    return true;
}

/** Record yang siap dikirim pada waktu `now` (pending dan sudah lewat backoff). */
export function isDue(record: QueueRecord, now: number): boolean {
    return record.status === 'pending' && record.nextAttemptAt <= now;
}

export const STALE_SYNCING_MS = 120_000;

export function isStaleSyncing(record: QueueRecord, now: number): boolean {
    return (
        record.status === 'syncing' &&
        (record.syncingAt === null || now - record.syncingAt > STALE_SYNCING_MS)
    );
}

/** Tandai galat jaringan/5xx: naikkan attempts dan jadwalkan backoff, sampai batas MAX_ATTEMPTS. */
export async function markRetryable(
    clientMutationId: string,
    error: string,
    now: number = Date.now(),
): Promise<QueueRecord | undefined> {
    const current = await loadVerified(clientMutationId);
    if (!current) {
        return undefined;
    }

    const attempts = current.attempts + 1;
    const exhausted = attempts >= MAX_ATTEMPTS;

    return updateQueueRecord(
        clientMutationId,
        {
            status: exhausted ? 'failed' : 'pending',
            attempts,
            nextAttemptAt: now + backoffDelayMs(attempts),
            lastError: error,
        },
        now,
    );
}
