/**
 * Status sinkronisasi agregat untuk indikator header dan badge per-record (T5C2-PR3, #1370).
 *
 * Modul murni: menerima daftar record yang sudah dipetakan dan menghasilkan ringkasan. UI tidak
 * menghitung ulang aturan di komponen, sehingga header, popover, dan badge selalu konsisten.
 */

import type { QueueStatus } from './queue';

export type AggregateSyncState =
    | 'offline'
    | 'syncing'
    | 'pending'
    | 'conflict'
    | 'failed'
    | 'idle';

export interface SyncSummary {
    state: AggregateSyncState;
    pending: number;
    syncing: number;
    conflict: number;
    failed: number;
}

export interface SyncRecordLike {
    status: QueueStatus;
}

/**
 * Prioritas tampilan: konflik dan galat mengalahkan antrean biasa (perlu tindakan pengguna),
 * lalu syncing/pending, lalu offline (tanpa antrean). `offline` hanya menang bila tidak ada
 * record yang perlu perhatian, agar pengguna tetap melihat konflik walau sedang offline.
 */
export function summarizeSync(
    records: readonly SyncRecordLike[],
    isOnline: boolean,
): SyncSummary {
    let pending = 0;
    let syncing = 0;
    let conflict = 0;
    let failed = 0;

    for (const record of records) {
        if (record.status === 'pending') pending += 1;
        else if (record.status === 'syncing') syncing += 1;
        else if (record.status === 'conflict') conflict += 1;
        else if (record.status === 'failed') failed += 1;
    }

    const state = resolveState({
        conflict,
        failed,
        syncing,
        pending,
        isOnline,
    });

    return { state, pending, syncing, conflict, failed };
}

function resolveState(input: {
    conflict: number;
    failed: number;
    syncing: number;
    pending: number;
    isOnline: boolean;
}): AggregateSyncState {
    if (input.conflict > 0) return 'conflict';
    if (input.failed > 0) return 'failed';
    if (input.syncing > 0) return 'syncing';
    if (input.pending > 0) return input.isOnline ? 'pending' : 'offline';
    return input.isOnline ? 'idle' : 'offline';
}

/** Jumlah yang perlu ditampilkan di badge header: antrean aktif + yang butuh tindakan. */
export function attentionCount(summary: SyncSummary): number {
    return (
        summary.pending + summary.syncing + summary.conflict + summary.failed
    );
}

/** Apakah record ini memblokir aksi destruktif pada dokumennya (ada konflik). */
export function hasBlockingConflict(
    records: readonly SyncRecordLike[],
): boolean {
    return records.some((record) => record.status === 'conflict');
}

export type SyncEntity =
    | 'stocktake'
    | 'goodsReceipt'
    | 'fieldSales'
    | 'unknown';

const ENTITY_BY_PREFIX: ReadonlyArray<[string, SyncEntity]> = [
    ['/api/inventory-stocktakes/', 'stocktake'],
    ['/api/goods-receipts/', 'goodsReceipt'],
];

const FIELD_SALES_VISITS_PATH = '/api/field-sales/visits';

function resolveEntity(path: string): SyncEntity {
    if (
        path === FIELD_SALES_VISITS_PATH ||
        path.startsWith(`${FIELD_SALES_VISITS_PATH}/`)
    ) {
        return 'fieldSales';
    }

    const match = ENTITY_BY_PREFIX.find(([prefix]) => path.startsWith(prefix));

    return match ? match[1] : 'unknown';
}

function resolveVerb(entity: SyncEntity, method: string, path: string): string {
    if (entity === 'fieldSales') {
        if (method === 'POST' && path === FIELD_SALES_VISITS_PATH) {
            return 'checkIn';
        }
        if (method === 'POST' && path.endsWith('/photos')) {
            return 'photoUpload';
        }

        return 'documentSave';
    }

    return method === 'POST' && path.endsWith('/items')
        ? 'countSave'
        : 'documentSave';
}

// Hanya membaca path (tanpa query/body) agar aman ditampilkan: tidak ada PII.
export function describeOperation(
    method: string,
    url: string,
): { entity: SyncEntity; operationKey: string } {
    const path = url.split('?')[0] ?? '';
    const entity = resolveEntity(path);
    const verb = resolveVerb(entity, method, path);

    return {
        entity,
        operationKey: `offline_sync.op.${entity}.${verb}`,
    };
}
