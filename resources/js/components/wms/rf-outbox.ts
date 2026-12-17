/**
 * Outbox offline pemindai RF WMS (Track 7C PR4, #1592).
 *
 * Disimpan di localStorage agar tahan reload dan tetap tersedia saat perangkat
 * kehilangan koneksi. Setiap operasi dikunci oleh `client_operation_id` (ULID)
 * yang juga menjadi kunci idempotensi di backend (`POST /api/wms/offline-scans`).
 * Resolusi konflik membuat operasi baru dengan `supersedes_operation_id` dan
 * `client_operation_id` baru, lalu menggantikan entri konflik di outbox.
 */

import { ulid } from '@/lib/offline/ulid';

import {
    isRfOperationType,
    normalizeConflictDetails,
    type RfConflictDetails,
    type RfConflictResolution,
    type RfNewOperationInput,
    type RfOperationPayload,
    type RfOutboxEntry,
    type RfOutboxStatus,
} from './rf-scanner-types';

export const RF_OUTBOX_STORAGE_KEY = 'erp.wms.rf.outbox.v1';

const OUTBOX_STATUSES: readonly RfOutboxStatus[] = [
    'pending',
    'syncing',
    'conflict',
    'failed',
];

function storageAvailable(): Storage | null {
    try {
        if (typeof localStorage === 'undefined') {
            return null;
        }

        return localStorage;
    } catch {
        return null;
    }
}

function isOutboxStatus(value: unknown): value is RfOutboxStatus {
    return (
        typeof value === 'string' &&
        (OUTBOX_STATUSES as readonly string[]).includes(value)
    );
}

function isOperationPayload(value: unknown): value is RfOperationPayload {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false;
    }

    const payload = value as Record<string, unknown>;

    return (
        typeof payload.client_operation_id === 'string' &&
        payload.client_operation_id !== '' &&
        isRfOperationType(payload.operation_type) &&
        typeof payload.warehouse_id === 'number' &&
        typeof payload.warehouse_bin_id === 'number' &&
        typeof payload.product_id === 'number' &&
        (payload.product_lot_id === null ||
            typeof payload.product_lot_id === 'number') &&
        typeof payload.quantity === 'string'
    );
}

function isOutboxEntry(value: unknown): value is RfOutboxEntry {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false;
    }

    const entry = value as Record<string, unknown>;

    return (
        typeof entry.clientOperationId === 'string' &&
        entry.clientOperationId !== '' &&
        isOperationPayload(entry.payload) &&
        isOutboxStatus(entry.status) &&
        typeof entry.attempts === 'number' &&
        typeof entry.createdAt === 'string' &&
        typeof entry.updatedAt === 'string' &&
        (entry.lastError === null || typeof entry.lastError === 'string') &&
        (entry.lastErrorCode === null ||
            typeof entry.lastErrorCode === 'string') &&
        (entry.conflict === null || typeof entry.conflict === 'object') &&
        (entry.response === null || typeof entry.response === 'object')
    );
}

function readRaw(): unknown[] {
    const storage = storageAvailable();

    if (storage === null) {
        return [];
    }

    try {
        const raw = storage.getItem(RF_OUTBOX_STORAGE_KEY);

        if (raw === null || raw === '') {
            return [];
        }

        const parsed: unknown = JSON.parse(raw);

        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

function writeRaw(entries: RfOutboxEntry[]): void {
    const storage = storageAvailable();

    if (storage === null) {
        return;
    }

    try {
        storage.setItem(RF_OUTBOX_STORAGE_KEY, JSON.stringify(entries));
    } catch {
        // Penyimpanan penuh/tidak tersedia: antrean tetap di memori halaman.
    }
}

/** Baca seluruh entri outbox yang valid, terurut sesuai waktu pembuatan (FIFO). */
export function readRfOutbox(): RfOutboxEntry[] {
    return readRaw()
        .filter(isOutboxEntry)
        .sort((left, right) => left.createdAt.localeCompare(right.createdAt));
}

function buildPayload(
    clientOperationId: string,
    input: RfNewOperationInput,
): RfOperationPayload {
    const payload: RfOperationPayload = {
        client_operation_id: clientOperationId,
        operation_type: input.operation_type,
        warehouse_id: input.warehouse_id,
        warehouse_bin_id: input.warehouse_bin_id,
        product_id: input.product_id,
        product_lot_id: input.product_lot_id,
        quantity: input.quantity,
        scanned_barcode: input.scanned_barcode ?? null,
        scanned_at: new Date().toISOString(),
    };

    if (input.alternate_warehouse_bin_id !== undefined) {
        payload.alternate_warehouse_bin_id = input.alternate_warehouse_bin_id;
    }

    if (input.alternate_product_lot_id !== undefined) {
        payload.alternate_product_lot_id = input.alternate_product_lot_id;
    }

    return payload;
}

/** Tambahkan operasi baru ke outbox dengan `client_operation_id` ULID unik. */
export function enqueueRfOperation(input: RfNewOperationInput): RfOutboxEntry {
    const clientOperationId = ulid();
    const now = new Date().toISOString();
    const entry: RfOutboxEntry = {
        clientOperationId,
        payload: buildPayload(clientOperationId, input),
        status: 'pending',
        attempts: 0,
        createdAt: now,
        updatedAt: now,
        lastError: null,
        lastErrorCode: null,
        conflict: null,
        response: null,
        ...(input.labels ? { labels: input.labels } : {}),
    };

    const entries = readRfOutbox();
    entries.push(entry);
    writeRaw(entries);

    return entry;
}

export function patchRfOutboxEntry(
    clientOperationId: string,
    patch: Partial<
        Omit<RfOutboxEntry, 'clientOperationId' | 'payload' | 'createdAt'>
    >,
): RfOutboxEntry | null {
    const entries = readRfOutbox();
    const index = entries.findIndex(
        (entry) => entry.clientOperationId === clientOperationId,
    );

    if (index === -1) {
        return null;
    }

    const current = entries[index];

    if (!current) {
        return null;
    }

    const updated: RfOutboxEntry = {
        ...current,
        ...patch,
        updatedAt: new Date().toISOString(),
    };
    entries[index] = updated;
    writeRaw(entries);

    return updated;
}

export function removeRfOutboxEntry(clientOperationId: string): boolean {
    const entries = readRfOutbox();
    const next = entries.filter(
        (entry) => entry.clientOperationId !== clientOperationId,
    );

    if (next.length === entries.length) {
        return false;
    }

    writeRaw(next);

    return true;
}

/**
 * Ganti entri konflik dengan operasi resolusi baru yang menunjuk operasi lama
 * lewat `supersedes_operation_id`.
 */
export function resolveRfConflict(
    entry: RfOutboxEntry,
    resolution: RfConflictResolution,
): RfOutboxEntry | null {
    const entries = readRfOutbox();
    const index = entries.findIndex(
        (candidate) => candidate.clientOperationId === entry.clientOperationId,
    );

    if (index === -1) {
        return null;
    }

    const current = entries[index];

    if (!current) {
        return null;
    }

    const newId = ulid();
    const now = new Date().toISOString();
    const nextPayload: RfOperationPayload = {
        ...current.payload,
        client_operation_id: newId,
        supersedes_operation_id: current.payload.client_operation_id,
        resolution_strategy: resolution.strategy,
    };

    if (resolution.strategy === 'use_alternate') {
        nextPayload.alternate_warehouse_bin_id =
            resolution.alternate.warehouse_bin_id;
        nextPayload.alternate_product_lot_id =
            resolution.alternate.product_lot_id;
    } else {
        delete nextPayload.alternate_warehouse_bin_id;
        delete nextPayload.alternate_product_lot_id;
    }

    const replacement: RfOutboxEntry = {
        clientOperationId: newId,
        payload: nextPayload,
        status: 'pending',
        attempts: 0,
        createdAt: now,
        updatedAt: now,
        lastError: null,
        lastErrorCode: null,
        conflict: null,
        response: null,
        ...(current.labels ? { labels: current.labels } : {}),
    };

    entries[index] = replacement;
    writeRaw(entries);

    return replacement;
}

/** Dipakai pengujian/operasi pemeliharaan untuk mengosongkan outbox. */
export function clearRfOutbox(): void {
    writeRaw([]);
}

/** Ambil detail konflik dari respons backend (field `details` atau alias `conflict`). */
export function extractConflictDetails(
    body: unknown,
): RfConflictDetails | null {
    if (body === null || typeof body !== 'object' || Array.isArray(body)) {
        return null;
    }

    const record = body as Record<string, unknown>;

    return normalizeConflictDetails(record.details ?? record.conflict ?? null);
}
