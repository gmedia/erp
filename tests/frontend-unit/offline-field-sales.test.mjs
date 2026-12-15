// Unit test operasi offline kunjungan Field Sales (T5C2-PR2b, #1381).
//
// Mencakup: deskriptor operasi (check-in/check-out/catatan/foto), URL & urutan, builder payload
// (termasuk mutasi final foto berbasis upload_id), status sinkronisasi, header Idempotency-Key,
// dedupe antrean, dan klasifikasi hasil replay (failed/conflict/retry backoff).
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
const outDir = mkdtempSync(join(tmpdir(), 'offline-field-sales-'));

let operations;
let syncStatus;
let queue;
let replay;
let bootstrap;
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
                "export * as operations from './resources/js/lib/offline/operations.ts';",
                "export * as syncStatus from './resources/js/lib/offline/sync-status.ts';",
                "export * as queue from './resources/js/lib/offline/queue.ts';",
                "export * as replay from './resources/js/lib/offline/replay.ts';",
                "export * as bootstrap from './resources/js/lib/offline/bootstrap.ts';",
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
                        path: 'capacitor-stub',
                        namespace: 'stub',
                    }));
                    b.onResolve(
                        { filter: /^@aparajita\/capacitor-secure-storage$/ },
                        () => ({ path: 'secure-stub', namespace: 'stub' }),
                    );
                    b.onResolve({ filter: /^axios$/ }, () => ({
                        path: 'axios-pkg-stub',
                        namespace: 'stub',
                    }));
                    b.onResolve({ filter: /^@\/lib\/axios$/ }, () => ({
                        path: 'axios-instance-stub',
                        namespace: 'stub',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => {
                        if (args.path === 'capacitor-stub') {
                            return {
                                contents:
                                    'export const Capacitor = { isNativePlatform: () => false };',
                                loader: 'js',
                            };
                        }
                        if (args.path === 'secure-stub') {
                            return {
                                contents: 'export const SecureStorage = {};',
                                loader: 'js',
                            };
                        }
                        if (args.path === 'axios-pkg-stub') {
                            return {
                                contents:
                                    'export const isAxiosError = (error) => Boolean(error && error.isAxiosError);',
                                loader: 'js',
                            };
                        }
                        return {
                            contents: `
globalThis.__axiosStub = { calls: [], response: { status: 200, data: {} }, error: null };
export default {
    request: async (config) => {
        globalThis.__axiosStub.calls.push(config);
        if (globalThis.__axiosStub.error) {
            throw globalThis.__axiosStub.error;
        }
        return globalThis.__axiosStub.response;
    },
};
`,
                            loader: 'js',
                        };
                    });
                },
            },
        ],
    });

    const bundle = await import(pathToFileURL(join(outDir, 'bundle.mjs')).href);
    operations = bundle.operations;
    syncStatus = bundle.syncStatus;
    queue = bundle.queue;
    replay = bundle.replay;
    bootstrap = bundle.bootstrap;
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
    globalThis.__axiosStub = {
        calls: [],
        response: { status: 200, data: {} },
        error: null,
    };
});

const VISIT_ULID = '01HZXKQ8V3T5M7N9P1R3S5U7W9';
const MUTATION_ID = '01J0000000000000000000000A';

describe('deskriptor operasi kunjungan Field Sales', () => {
    it('check-in, check-out, catatan, dan foto dapat diantrekan offline', () => {
        assert.equal(operations.canQueueOffline('fieldSales.checkIn'), true);
        assert.equal(operations.canQueueOffline('fieldSales.checkOut'), true);
        assert.equal(operations.canQueueOffline('fieldSales.updateNotes'), true);
        assert.equal(operations.canQueueOffline('fieldSales.attachPhoto'), true);

        assert.equal(
            operations.OFFLINE_OPERATIONS['fieldSales.checkIn'].method,
            'POST',
        );
        assert.equal(
            operations.OFFLINE_OPERATIONS['fieldSales.checkOut'].method,
            'PATCH',
        );
        assert.equal(
            operations.OFFLINE_OPERATIONS['fieldSales.updateNotes'].method,
            'PATCH',
        );
        assert.equal(
            operations.OFFLINE_OPERATIONS['fieldSales.attachPhoto'].method,
            'POST',
        );
        assert.equal(
            operations.OFFLINE_OPERATIONS['fieldSales.attachPhoto'].pathKind,
            'photos',
        );
    });

    it('routing: online langsung, offline masuk antrean', () => {
        for (const key of [
            'fieldSales.checkIn',
            'fieldSales.checkOut',
            'fieldSales.updateNotes',
            'fieldSales.attachPhoto',
        ]) {
            assert.equal(
                operations.resolveOperationRoute(key, true),
                'direct',
            );
            assert.equal(
                operations.resolveOperationRoute(key, false),
                'queue',
            );
        }
    });

    it('URL operasi memakai ULID kunjungan dan koleksi tanpa id untuk check-in', () => {
        assert.equal(
            operations.buildOperationUrl('fieldSales.checkIn'),
            '/api/field-sales/visits',
        );
        assert.equal(
            operations.buildOperationUrl('fieldSales.checkIn', null),
            '/api/field-sales/visits',
        );
        assert.equal(
            operations.buildOperationUrl('fieldSales.checkOut', VISIT_ULID),
            `/api/field-sales/visits/${VISIT_ULID}`,
        );
        assert.equal(
            operations.buildOperationUrl('fieldSales.updateNotes', VISIT_ULID),
            `/api/field-sales/visits/${VISIT_ULID}`,
        );
        assert.equal(
            operations.buildOperationUrl('fieldSales.attachPhoto', VISIT_ULID),
            `/api/field-sales/visits/${VISIT_ULID}/photos`,
        );
    });

    it('operasi dokumen tanpa id ditolak, URL stocktake/GR tidak berubah', () => {
        assert.throws(
            () => operations.buildOperationUrl('fieldSales.checkOut', null),
            /offline_operation_document_required/,
        );
        assert.equal(
            operations.buildOperationUrl('stocktake.submit', 42),
            '/api/inventory-stocktakes/42',
        );
        assert.equal(
            operations.buildOperationUrl('goodsReceipt.saveDraft', '7'),
            '/api/goods-receipts/7',
        );
    });
});

describe('builder payload kunjungan Field Sales', () => {
    it('check-in membawa pelanggan/prospek, tujuan, catatan, koordinat, dan consent', () => {
        const payload = operations.buildFieldSalesCheckInPayload({
            customer_id: 12,
            crm_lead_id: 34,
            purpose: 'Kunjungan rutin',
            notes: 'Bawa katalog',
            check_in_lat: -6.2,
            check_in_lng: 106.8166667,
            check_in_accuracy_m: 12.5,
            consent_given: true,
        });

        assert.deepEqual(payload, {
            customer_id: 12,
            crm_lead_id: 34,
            purpose: 'Kunjungan rutin',
            notes: 'Bawa katalog',
            check_in_lat: -6.2,
            check_in_lng: 106.8166667,
            check_in_accuracy_m: 12.5,
            consent_given: true,
        });
    });

    it('check-in tanpa rujukan tidak mengirim key kosong', () => {
        const payload = operations.buildFieldSalesCheckInPayload({
            check_in_lat: -6.2,
            check_in_lng: 106.8,
            consent_given: true,
        });

        assert.equal('customer_id' in payload, false);
        assert.equal('crm_lead_id' in payload, false);
        assert.equal('check_in_accuracy_m' in payload, false);
    });

    it('check-out memaksa status completed dan catatan opsional', () => {
        assert.deepEqual(
            operations.buildFieldSalesCheckOutPayload({
                check_out_lat: -6.21,
                check_out_lng: 106.82,
                notes: 'Selesai',
            }),
            {
                status: 'completed',
                check_out_lat: -6.21,
                check_out_lng: 106.82,
                notes: 'Selesai',
            },
        );

        const withoutNotes = operations.buildFieldSalesCheckOutPayload({
            check_out_lat: -6.21,
            check_out_lng: 106.82,
        });
        assert.equal('notes' in withoutNotes, false);
    });

    it('catatan mengirim null untuk mengosongkan', () => {
        assert.deepEqual(operations.buildFieldSalesNotesPayload('Tindak lanjut'), {
            notes: 'Tindak lanjut',
        });
        assert.deepEqual(operations.buildFieldSalesNotesPayload(null), {
            notes: null,
        });
    });

    it('mutasi final foto memakai upload_id ber-purpose field_sales_visit_photo', () => {
        assert.equal(
            operations.FIELD_SALES_VISIT_PHOTO_PURPOSE,
            'field_sales_visit_photo',
        );

        const payload = operations.buildFieldSalesPhotoAttachPayload({
            upload_id: `  ${VISIT_ULID}  `,
            taken_at: '2026-12-15T09:00:00Z',
            lat: -6.2005,
            lng: 106.817,
        });

        assert.deepEqual(payload, {
            upload_id: VISIT_ULID,
            taken_at: '2026-12-15T09:00:00Z',
            lat: -6.2005,
            lng: 106.817,
        });
        assert.throws(
            () => operations.buildFieldSalesPhotoAttachPayload({ upload_id: '  ' }),
            /field_sales_photo_upload_id_required/,
        );
    });
});

describe('urutan pengiriman kunjungan Field Sales', () => {
    it('check-in lebih dulu, lalu catatan, foto, dan check-out', () => {
        const queued = [
            { key: 'fieldSales.checkOut', id: 'out' },
            { key: 'fieldSales.attachPhoto', id: 'photo' },
            { key: 'fieldSales.updateNotes', id: 'notes' },
            { key: 'fieldSales.checkIn', id: 'in' },
        ];

        assert.deepEqual(
            operations.orderOperations(queued).map((item) => item.id),
            ['in', 'notes', 'photo', 'out'],
        );
    });

    it('antar kelompok tidak mengubah urutan enqueue', () => {
        const queued = [
            { key: 'fieldSales.checkIn', id: 'f1' },
            { key: 'stocktake.saveCounts', id: 's1' },
            { key: 'fieldSales.checkIn', id: 'f2' },
        ];

        assert.deepEqual(
            operations.orderOperations(queued).map((item) => item.id),
            ['f1', 's1', 'f2'],
        );
    });
});

describe('status sinkronisasi per operasi kunjungan', () => {
    const visitUrl = `/api/field-sales/visits/${VISIT_ULID}`;

    it('pending/syncing -> pending; failed/conflict menang; synced -> none', () => {
        assert.equal(
            operations.summarizeSyncState(
                [{ url: visitUrl, status: 'pending' }],
                visitUrl,
            ),
            'pending',
        );
        assert.equal(
            operations.summarizeSyncState(
                [{ url: visitUrl, status: 'syncing' }],
                visitUrl,
            ),
            'pending',
        );
        assert.equal(
            operations.summarizeSyncState(
                [{ url: visitUrl, status: 'failed' }],
                visitUrl,
            ),
            'failed',
        );
        assert.equal(
            operations.summarizeSyncState(
                [
                    { url: visitUrl, status: 'failed' },
                    { url: visitUrl, status: 'conflict' },
                ],
                visitUrl,
            ),
            'conflict',
        );
        assert.equal(
            operations.summarizeSyncState(
                [{ url: visitUrl, status: 'synced' }],
                visitUrl,
            ),
            'none',
        );
    });

    it('describeOperation memetakan check-in, update, dan foto tanpa PII', () => {
        assert.deepEqual(
            syncStatus.describeOperation(
                'POST',
                '/api/field-sales/visits',
            ),
            {
                entity: 'fieldSales',
                operationKey: 'offline_sync.op.fieldSales.checkIn',
            },
        );
        assert.deepEqual(
            syncStatus.describeOperation(
                'PATCH',
                `/api/field-sales/visits/${VISIT_ULID}?token=secret`,
            ),
            {
                entity: 'fieldSales',
                operationKey: 'offline_sync.op.fieldSales.documentSave',
            },
        );
        assert.deepEqual(
            syncStatus.describeOperation(
                'POST',
                `/api/field-sales/visits/${VISIT_ULID}/photos`,
            ),
            {
                entity: 'fieldSales',
                operationKey: 'offline_sync.op.fieldSales.photoUpload',
            },
        );
    });
});

describe('antrean, idempotensi, dan replay kunjungan Field Sales', () => {
    it('enqueue ulang dengan clientMutationId sama tidak menduplikasi record', async () => {
        const input = {
            clientMutationId: MUTATION_ID,
            method: 'POST',
            url: operations.buildOperationUrl('fieldSales.checkIn'),
            body: operations.buildFieldSalesCheckInPayload({
                check_in_lat: -6.2,
                check_in_lng: 106.8,
                consent_given: true,
            }),
            now: 1000,
        };

        await queue.enqueueMutation(input);
        await queue.enqueueMutation(input);

        const records = await queue.listQueueRecords();
        assert.equal(records.length, 1);
        assert.equal(records[0].method, 'POST');
        assert.equal(records[0].url, '/api/field-sales/visits');
        assert.equal(records[0].status, 'pending');
    });

    it('axiosMutationSender mengirim Idempotency-Key = clientMutationId dan error_code', async () => {
        globalThis.__axiosStub.response = {
            status: 201,
            data: { data: { ulid: VISIT_ULID } },
        };

        const item = {
            clientMutationId: MUTATION_ID,
            method: 'POST',
            url: `/api/field-sales/visits/${VISIT_ULID}/photos`,
            status: 'pending',
            attempts: 0,
            nextAttemptAt: 1000,
            createdAt: 1000,
            updatedAt: 1000,
            lastError: null,
            lastErrorCode: null,
            syncingAt: null,
            body: { upload_id: VISIT_ULID },
        };

        const result = await bootstrap.axiosMutationSender(item);
        assert.deepEqual(result, { status: 201, errorCode: null });

        const [call] = globalThis.__axiosStub.calls;
        assert.equal(call.method, 'POST');
        assert.equal(call.url, item.url);
        assert.equal(call.headers['Idempotency-Key'], MUTATION_ID);
        assert.deepEqual(call.data, item.body);

        globalThis.__axiosStub.response = {
            status: 422,
            data: { error_code: 'field_sales.visit_already_active' },
        };
        const failed = await bootstrap.axiosMutationSender(item);
        assert.deepEqual(failed, {
            status: 422,
            errorCode: 'field_sales.visit_already_active',
        });
    });

    it('flush 2xx menghapus record (synced) dan mengirim body terdekripsi', async () => {
        const url = operations.buildOperationUrl(
            'fieldSales.checkOut',
            VISIT_ULID,
        );
        const body = operations.buildFieldSalesCheckOutPayload({
            check_out_lat: -6.21,
            check_out_lng: 106.82,
            notes: 'Selesai',
        });

        await queue.enqueueMutation({
            clientMutationId: MUTATION_ID,
            method: 'PATCH',
            url,
            body,
            now: 1000,
        });

        const sent = [];
        await replay.flushQueue(async (item) => {
            sent.push(item);
            return { status: 200 };
        }, 1000);

        assert.equal(sent.length, 1);
        assert.equal(sent[0].method, 'PATCH');
        assert.equal(sent[0].url, url);
        assert.equal(sent[0].clientMutationId, MUTATION_ID);
        assert.deepEqual(sent[0].body, body);
        assert.deepEqual(await queue.listQueueRecords(), []);
    });

    it('4xx validasi -> failed dengan error_code dan tidak di-retry otomatis', async () => {
        await queue.enqueueMutation({
            clientMutationId: MUTATION_ID,
            method: 'PATCH',
            url: operations.buildOperationUrl(
                'fieldSales.updateNotes',
                VISIT_ULID,
            ),
            body: operations.buildFieldSalesNotesPayload('Catatan'),
            now: 1000,
        });

        let hits = 0;
        const sender = async () => {
            hits += 1;
            return {
                status: 422,
                errorCode: 'field_sales.visit_not_checked_in',
            };
        };

        await replay.flushQueue(sender, 1000);
        let records = await queue.listQueueRecords();
        assert.equal(records.length, 1);
        assert.equal(records[0].status, 'failed');
        assert.equal(records[0].lastError, 'http_422');
        assert.equal(records[0].lastErrorCode, 'field_sales.visit_not_checked_in');

        await replay.flushQueue(sender, 999_999);
        assert.equal(hits, 1);
    });

    it('5xx -> pending dengan backoff eksponensial, lalu sukses saat jatuh tempo', async () => {
        await queue.enqueueMutation({
            clientMutationId: MUTATION_ID,
            method: 'POST',
            url: operations.buildOperationUrl(
                'fieldSales.attachPhoto',
                VISIT_ULID,
            ),
            body: operations.buildFieldSalesPhotoAttachPayload({
                upload_id: VISIT_ULID,
            }),
            now: 1000,
        });

        let hits = 0;
        let status = 500;
        const sender = async () => {
            hits += 1;
            return { status };
        };

        await replay.flushQueue(sender, 1000);
        let records = await queue.listQueueRecords();
        assert.equal(records[0].status, 'pending');
        assert.equal(records[0].attempts, 1);
        assert.equal(
            records[0].nextAttemptAt,
            1000 + queue.backoffDelayMs(1),
        );

        // Belum jatuh tempo: tidak dikirim ulang.
        await replay.flushQueue(sender, 1500);
        assert.equal(hits, 1);

        status = 201;
        await replay.flushQueue(sender, 1000 + queue.backoffDelayMs(1));
        assert.equal(hits, 2);
        records = await queue.listQueueRecords();
        assert.equal(records.length, 0);
    });

    it('409 konflik -> conflict dan payload dipertahankan', async () => {
        await queue.enqueueMutation({
            clientMutationId: MUTATION_ID,
            method: 'PATCH',
            url: operations.buildOperationUrl(
                'fieldSales.checkOut',
                VISIT_ULID,
            ),
            body: operations.buildFieldSalesCheckOutPayload({
                check_out_lat: -6.21,
                check_out_lng: 106.82,
            }),
            now: 1000,
        });

        await replay.flushQueue(async () => ({
            status: 409,
            errorCode: 'stale_record.conflict',
        }), 1000);

        const records = await queue.listQueueRecords();
        assert.equal(records[0].status, 'conflict');
        assert.equal(records[0].lastErrorCode, 'stale_record.conflict');
    });
});
