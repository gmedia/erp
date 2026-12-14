/**
 * Pemeriksaan integritas record antrean offline (T5C2-PR3, #1370).
 *
 * Setiap record ditulis bersama `checksum` = SHA-256 (hex) dari representasi kanonik
 * (field diurutkan, body sudah terenkripsi). Saat restore, record yang checksum-nya tidak cocok
 * atau strukturnya rusak TIDAK dihapus: dipindah ke store `quarantine` dan dicatat, agar pengguna
 * bisa melihat peringatan dan data tetap bisa diperiksa.
 *
 * Catatan: checksum mendeteksi korupsi acak/terpotong, bukan pemalsuan (body terenkripsi AES-GCM
 * sudah memberi autentikasi untuk body).
 */

import type { QueueRecord, QueueStatus } from './queue';

const QUEUE_STATUSES: readonly QueueStatus[] = [
    'pending',
    'syncing',
    'synced',
    'conflict',
    'failed',
];

/** Field yang ikut dalam checksum, diurutkan tetap agar hasil deterministik. */
const CHECKSUM_FIELDS = [
    'clientMutationId',
    'method',
    'url',
    'status',
    'attempts',
    'nextAttemptAt',
    'createdAt',
    'updatedAt',
    'lastError',
    'lastErrorCode',
    'body',
] as const;

/** Record yang disimpan = record logis + checksum. */
export type StoredQueueRecord = QueueRecord & { checksum: string };

export function canonicalize(record: QueueRecord): string {
    const source = record as unknown as Record<string, unknown>;
    const ordered: Record<string, unknown> = {};
    for (const field of CHECKSUM_FIELDS) {
        ordered[field] = source[field] ?? null;
    }

    return JSON.stringify(ordered);
}

function toHex(buffer: ArrayBuffer): string {
    return Array.from(new Uint8Array(buffer))
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');
}

/** SHA-256 hex dari representasi kanonik record. */
export async function computeChecksum(record: QueueRecord): Promise<string> {
    const digest = await crypto.subtle.digest(
        'SHA-256',
        new TextEncoder().encode(canonicalize(record)),
    );

    return toHex(digest);
}

export function stripChecksum(stored: StoredQueueRecord): QueueRecord {
    const copy: Partial<StoredQueueRecord> = { ...stored };
    delete copy.checksum;

    return copy as QueueRecord;
}

export async function sealRecord(
    record: QueueRecord,
): Promise<StoredQueueRecord> {
    return { ...record, checksum: await computeChecksum(record) };
}

/** Pemeriksaan struktur minimum agar record aman dibaca sebagai QueueRecord. */
export function hasValidShape(value: unknown): value is QueueRecord {
    if (value === null || typeof value !== 'object') {
        return false;
    }
    const record = value as Record<string, unknown>;

    return (
        typeof record.clientMutationId === 'string' &&
        record.clientMutationId.length > 0 &&
        typeof record.method === 'string' &&
        typeof record.url === 'string' &&
        QUEUE_STATUSES.includes(record.status as QueueStatus) &&
        typeof record.attempts === 'number' &&
        typeof record.nextAttemptAt === 'number' &&
        typeof record.createdAt === 'number' &&
        typeof record.updatedAt === 'number' &&
        (record.body === null || typeof record.body === 'object')
    );
}

export type IntegrityFailureReason =
    | 'malformed'
    | 'checksum_mismatch'
    | 'missing_checksum';

export type IntegrityVerdict =
    | { ok: true }
    | { ok: false; reason: IntegrityFailureReason };

/** Verifikasi satu record tersimpan. Tidak pernah melempar; hasilnya selalu verdict. */
export async function verifyStoredRecord(
    stored: unknown,
): Promise<IntegrityVerdict> {
    if (!hasValidShape(stored)) {
        return { ok: false, reason: 'malformed' };
    }
    const checksum = (stored as { checksum?: unknown }).checksum;
    if (typeof checksum !== 'string' || checksum.length === 0) {
        return { ok: false, reason: 'missing_checksum' };
    }

    const logical = stripChecksum(stored as StoredQueueRecord);
    const expected = await computeChecksum(logical);

    return expected === checksum
        ? { ok: true }
        : { ok: false, reason: 'checksum_mismatch' };
}
