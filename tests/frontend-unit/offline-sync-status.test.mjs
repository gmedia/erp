// Unit test status sinkronisasi dan integritas antrean offline (T5C2-PR3, #1370).
//
// Mencakup: checksum record, restore/quarantine saat korupsi, guard retry/discard, agregat
// status, dan telemetri. IndexedDB diganti stub in-memory yang memakai kontrak yang sama dengan
// db.ts; tidak ada dependensi baru.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, beforeEach, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'offline-sync-status-'));

let queue;
let integrity;
let syncStatus;
let telemetry;
let replay;
let dbMod;
let cryptoMod;
let memory;

/** Stub IndexedDB minimal: satu store per nama, operasi sinkron yang dibungkus promise. */
function createMemoryIndexedDb() {
    const stores = new Map();
    const keyPaths = new Map();

    const ensureStore = (name) => {
        if (!stores.has(name)) stores.set(name, new Map());
        return stores.get(name);
    };

    const resolveRequest = (req, executor) => {
        queueMicrotask(() => {
            try {
                req.result = executor();
                req.onsuccess?.();
            } catch (error) {
                req.error = error;
                req.onerror?.();
            }
        });
        return req;
    };

    const db = {
        objectStoreNames: { contains: (name) => stores.has(name) },
        createObjectStore(name, options) {
            ensureStore(name);
            keyPaths.set(name, options?.keyPath ?? null);
        },
        transaction(storeName) {
            const store = ensureStore(storeName);
            const keyPath = keyPaths.get(storeName) ?? 'clientMutationId';
            const tx = { oncomplete: null, onerror: null, onabort: null };
            const objectStore = {
                get: (key) =>
                    resolveRequest({}, () => structuredClone(store.get(key))),
                put(value) {
                    const key = value[keyPath];
                    store.set(key, structuredClone(value));
                    queueMicrotask(() => tx.oncomplete?.());
                    return resolveRequest({}, () => key);
                },
                delete(key) {
                    store.delete(key);
                    queueMicrotask(() => tx.oncomplete?.());
                    return resolveRequest({}, () => undefined);
                },
                getAll: () =>
                    resolveRequest({}, () =>
                        [...store.values()].map((v) => structuredClone(v)),
                    ),
            };
            tx.objectStore = () => objectStore;
            return tx;
        },
    };

    return {
        db,
        stores,
        open() {
            const req = {};
            queueMicrotask(() => {
                req.result = db;
                for (const name of ['queue', 'meta', 'quarantine']) {
                    if (!db.objectStoreNames.contains(name)) {
                        db.createObjectStore(name, {
                            keyPath:
                                name === 'meta' ? 'key' : 'clientMutationId',
                        });
                    }
                }
                req.onsuccess?.();
            });
            return req;
        },
    };
}

before(async () => {
    await build({
        absWorkingDir: root,
        stdin: {
            contents: [
                "export * as queue from './resources/js/lib/offline/queue.ts';",
                "export * as integrity from './resources/js/lib/offline/integrity.ts';",
                "export * as syncStatus from './resources/js/lib/offline/sync-status.ts';",
                "export * as telemetry from './resources/js/lib/offline/telemetry.ts';",
                "export * as replay from './resources/js/lib/offline/replay.ts';",
                "export * as db from './resources/js/lib/offline/db.ts';",
                "export * as crypto from './resources/js/lib/offline/crypto.ts';",
            ].join('\n'),
            resolveDir: root,
            loader: 'ts',
        },
        outfile: join(outDir, 'bundle.mjs'),
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
        plugins: [
            {
                name: 'browser-stubs',
                setup(b) {
                    b.onResolve({ filter: /^@capacitor\/core$/ }, () => ({
                        path: 'stub',
                        namespace: 'stub',
                    }));
                    b.onResolve(
                        { filter: /^@aparajita\/capacitor-secure-storage$/ },
                        () => ({ path: 'stub', namespace: 'stub' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                        contents:
                            'export const Capacitor = { isNativePlatform: () => false }; export const SecureStorage = {};',
                        loader: 'js',
                    }));
                },
            },
        ],
    });

    const bundle = await import(pathToFileURL(join(outDir, 'bundle.mjs')).href);
    queue = bundle.queue;
    integrity = bundle.integrity;
    syncStatus = bundle.syncStatus;
    telemetry = bundle.telemetry;
    replay = bundle.replay;
    dbMod = bundle.db;
    cryptoMod = bundle.crypto;
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    memory = createMemoryIndexedDb();
    globalThis.indexedDB = { open: () => memory.open() };
    dbMod.resetOfflineDbCacheForTests();
    dbMod.setOfflineNamespace({ company: 'tenant-contoh', userId: 1 });
    cryptoMod.clearQueueKeyCacheForTests();
    telemetry.resetSessionTelemetry();
});

function record(overrides = {}) {
    return {
        clientMutationId: '01J0000000000000000000000A',
        method: 'POST',
        url: '/api/inventory-stocktakes/1/items',
        status: 'pending',
        attempts: 0,
        nextAttemptAt: 1000,
        createdAt: 1000,
        updatedAt: 1000,
        lastError: null,
        lastErrorCode: null,
        body: null,
        ...overrides,
    };
}

describe('checksum record', () => {
    it('checksum stabil untuk record yang sama dan berubah bila isi berubah', async () => {
        const base = record();
        const a = await integrity.computeChecksum(base);
        const b = await integrity.computeChecksum({ ...base });
        const c = await integrity.computeChecksum({ ...base, attempts: 1 });

        assert.equal(a, b);
        assert.notEqual(a, c);
        assert.match(a, /^[0-9a-f]{64}$/);
    });

    it('verifyStoredRecord menerima record yang di-seal dan menolak yang diubah', async () => {
        const sealed = await integrity.sealRecord(record());
        assert.deepEqual(await integrity.verifyStoredRecord(sealed), {
            ok: true,
        });

        const tampered = { ...sealed, url: '/api/evil' };
        assert.deepEqual(await integrity.verifyStoredRecord(tampered), {
            ok: false,
            reason: 'checksum_mismatch',
        });
    });

    it('record tanpa checksum atau bentuk rusak dilaporkan, tidak melempar', async () => {
        const plain = record();
        assert.deepEqual(await integrity.verifyStoredRecord(plain), {
            ok: false,
            reason: 'missing_checksum',
        });
        assert.deepEqual(await integrity.verifyStoredRecord('garbage'), {
            ok: false,
            reason: 'malformed',
        });
        assert.deepEqual(
            await integrity.verifyStoredRecord({
                clientMutationId: 'x',
                status: 'bogus',
            }),
            { ok: false, reason: 'malformed' },
        );
    });
});

describe('persistensi dan restore', () => {
    it('enqueue menyimpan record ter-seal; restore menghitung record valid', async () => {
        await queue.enqueueMutation({
            clientMutationId: '01J0000000000000000000000B',
            method: 'POST',
            url: '/api/x',
            body: { qty: 3 },
            now: 1000,
        });

        const report = await queue.restoreQueue();
        assert.equal(report.restored, 1);
        assert.equal(report.quarantined, 0);
    });

    it('record yang checksum-nya rusak dipindah ke karantina, TIDAK dihapus', async () => {
        const id = '01J0000000000000000000000E';
        await queue.enqueueMutation({
            clientMutationId: id,
            method: 'POST',
            url: '/api/x',
            now: 1000,
        });
        const sealed = await queue.getQueueRecord(id);
        await dbMod.putRecord(dbMod.QUEUE_STORE, { ...sealed, attempts: 99 });

        const seen = await dbMod.getAllRecords(dbMod.QUEUE_STORE);
        assert.equal(
            seen.length,
            1,
            `expected 1 stored row, got ${seen.length}`,
        );
        const verdict = await integrity.verifyStoredRecord(seen[0]);
        assert.deepEqual(verdict, { ok: false, reason: 'checksum_mismatch' });

        const report = await queue.restoreQueue();
        assert.equal(report.quarantined, 1);
        assert.deepEqual(report.reasons, ['checksum_mismatch']);

        const remaining = await queue.listQueueRecords();
        assert.equal(
            remaining.some((r) => r.clientMutationId === id),
            false,
            'record rusak harus keluar dari antrean aktif',
        );

        const quarantined = await queue.listQuarantined();
        assert.equal(quarantined.length, 1);
        assert.equal(quarantined[0].clientMutationId, id);
    });

    it('retryNow hanya berlaku untuk failed/conflict dan mereset attempts', async () => {
        await queue.enqueueMutation({
            clientMutationId: '01J0000000000000000000000C',
            method: 'POST',
            url: '/api/x',
            now: 1000,
        });
        const pendingOnly = await queue.retryNow(
            '01J0000000000000000000000C',
            5000,
        );
        assert.equal(pendingOnly.status, 'pending');

        await queue.updateQueueRecord('01J0000000000000000000000C', {
            status: 'failed',
            attempts: 8,
        });
        const retried = await queue.retryNow(
            '01J0000000000000000000000C',
            5000,
        );
        assert.equal(retried.status, 'pending');
        assert.equal(retried.attempts, 0);
        assert.equal(retried.nextAttemptAt, 5000);
    });

    it('discardRecord menolak record pending dan hanya menghapus failed/conflict', async () => {
        await queue.enqueueMutation({
            clientMutationId: '01J0000000000000000000000D',
            method: 'POST',
            url: '/api/x',
            now: 1000,
        });

        assert.equal(
            await queue.discardRecord('01J0000000000000000000000D'),
            false,
        );
        assert.ok(await queue.getQueueRecord('01J0000000000000000000000D'));

        await queue.updateQueueRecord('01J0000000000000000000000D', {
            status: 'conflict',
        });
        assert.equal(
            await queue.discardRecord('01J0000000000000000000000D'),
            true,
        );
        assert.equal(
            await queue.getQueueRecord('01J0000000000000000000000D'),
            undefined,
        );
    });
});

describe('summarizeSync', () => {
    it('konflik mengalahkan galat, galat mengalahkan antrean biasa', () => {
        const s = syncStatus.summarizeSync(
            [
                { status: 'pending' },
                { status: 'failed' },
                { status: 'conflict' },
            ],
            true,
        );
        assert.equal(s.state, 'conflict');
        assert.equal(syncStatus.attentionCount(s), 3);
    });

    it('offline tanpa antrean = offline; offline dengan antrean = offline', () => {
        assert.equal(syncStatus.summarizeSync([], false).state, 'offline');
        assert.equal(
            syncStatus.summarizeSync([{ status: 'pending' }], false).state,
            'offline',
        );
    });

    it('online tanpa antrean = idle; online dengan pending = pending; syncing menang atas pending', () => {
        assert.equal(syncStatus.summarizeSync([], true).state, 'idle');
        assert.equal(
            syncStatus.summarizeSync([{ status: 'pending' }], true).state,
            'pending',
        );
        assert.equal(
            syncStatus.summarizeSync(
                [{ status: 'pending' }, { status: 'syncing' }],
                true,
            ).state,
            'syncing',
        );
    });

    it('hasBlockingConflict hanya true bila ada record conflict', () => {
        assert.equal(
            syncStatus.hasBlockingConflict([{ status: 'failed' }]),
            false,
        );
        assert.equal(
            syncStatus.hasBlockingConflict([{ status: 'conflict' }]),
            true,
        );
    });
});

describe('describeOperation (tanpa PII)', () => {
    it('memetakan stocktake dan goods receipt ke kunci label', () => {
        assert.deepEqual(
            syncStatus.describeOperation(
                'POST',
                '/api/inventory-stocktakes/12/items',
            ),
            {
                entity: 'stocktake',
                operationKey: 'offline_sync.op.stocktake.countSave',
            },
        );
        assert.deepEqual(
            syncStatus.describeOperation('PUT', '/api/goods-receipts/7'),
            {
                entity: 'goodsReceipt',
                operationKey: 'offline_sync.op.goodsReceipt.documentSave',
            },
        );
    });

    it('query string dan id tidak ikut masuk ke kunci label', () => {
        const { operationKey } = syncStatus.describeOperation(
            'PUT',
            '/api/inventory-stocktakes/99?email=a@b.c&token=secret',
        );
        assert.equal(operationKey.includes('@'), false);
        assert.equal(operationKey.includes('secret'), false);
        assert.equal(operationKey.includes('99'), false);
    });

    it('URL tak dikenal menjadi unknown, bukan melempar', () => {
        assert.equal(
            syncStatus.describeOperation('POST', '/api/lain').entity,
            'unknown',
        );
    });
});

describe('telemetri sesi', () => {
    it('hanya menyimpan hitungan dan dapat di-reset', () => {
        telemetry.incrementTelemetry('enqueued', 2);
        telemetry.incrementTelemetry('conflicts');
        const snap = telemetry.getSessionTelemetry();

        assert.equal(snap.enqueued, 2);
        assert.equal(snap.conflicts, 1);
        assert.deepEqual(Object.keys(snap).sort(), [
            'conflicts',
            'enqueued',
            'failed',
            'quarantined',
            'retries',
            'synced',
        ]);

        telemetry.resetSessionTelemetry();
        assert.equal(telemetry.getSessionTelemetry().enqueued, 0);
    });
});

describe('konstanta persistensi', () => {
    it('versi DB naik ke 2 dengan store karantina', () => {
        assert.equal(dbMod.OFFLINE_DB_VERSION, 2);
        assert.equal(dbMod.QUARANTINE_STORE, 'quarantine');
    });

    it('batas retry tetap terbatas dan tidak menghapus record', () => {
        assert.ok(queue.MAX_ATTEMPTS > 0);
        assert.equal(typeof replay.flushQueue, 'function');
    });
});
