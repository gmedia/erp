// Unit test deskriptor operasi offline stocktake + goods receipt (T5C2-PR2, #1369).
//
// Menguji logika murni: routing online/antrean/diblokir, URL operasi, dan urutan pengiriman
// dalam satu kelompok. Modul tidak mengimpor IndexedDB/axios sehingga cukup di-bundle untuk Node.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'offline-operations-'));

let ops;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: { operations: 'resources/js/lib/offline/operations.ts' },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    ops = await import(pathToFileURL(join(outDir, 'operations.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('deskriptor operasi', () => {
    it('stocktake dapat diantrekan offline, goods receipt posting tidak', () => {
        assert.equal(ops.canQueueOffline('stocktake.saveCounts'), true);
        assert.equal(ops.canQueueOffline('stocktake.submit'), true);
        assert.equal(ops.canQueueOffline('goodsReceipt.saveDraft'), true);
        assert.equal(ops.canQueueOffline('goodsReceipt.post'), false);
    });

    it('routing: online selalu langsung; offline membedakan antrean dan blokir', () => {
        assert.equal(
            ops.resolveOperationRoute('goodsReceipt.post', true),
            'direct',
        );
        assert.equal(
            ops.resolveOperationRoute('stocktake.saveCounts', false),
            'queue',
        );
        assert.equal(
            ops.resolveOperationRoute('goodsReceipt.post', false),
            'blocked',
        );
    });

    it('URL hitungan baris menunjuk ke /items, dokumen ke route induk', () => {
        assert.equal(
            ops.buildOperationUrl('stocktake.saveCounts', 42),
            '/api/inventory-stocktakes/42/items',
        );
        assert.equal(
            ops.buildOperationUrl('stocktake.submit', 42),
            '/api/inventory-stocktakes/42',
        );
        assert.equal(
            ops.buildOperationUrl('goodsReceipt.saveDraft', '7'),
            '/api/goods-receipts/7',
        );
    });

    it('metode HTTP sesuai kontrak backend', () => {
        assert.equal(
            ops.OFFLINE_OPERATIONS['stocktake.saveCounts'].method,
            'POST',
        );
        assert.equal(ops.OFFLINE_OPERATIONS['stocktake.submit'].method, 'PUT');
        assert.equal(ops.OFFLINE_OPERATIONS['goodsReceipt.post'].method, 'PUT');
    });
});

describe('resolver operasi dokumen (wiring form)', () => {
    it('create tanpa id dokumen tidak pernah masuk jalur offline', () => {
        assert.equal(
            ops.resolveDocumentOperation({
                entity: 'stocktake',
                status: 'draft',
                documentId: null,
            }),
            null,
        );
        assert.equal(
            ops.resolveDocumentOperation({
                entity: 'goodsReceipt',
                status: 'draft',
                documentId: undefined,
            }),
            null,
        );
    });

    it('stocktake: draft -> saveDraft, completed -> submit', () => {
        assert.equal(
            ops.resolveDocumentOperation({
                entity: 'stocktake',
                status: 'draft',
                documentId: 'ulid-1',
            }),
            'stocktake.saveDraft',
        );
        assert.equal(
            ops.resolveDocumentOperation({
                entity: 'stocktake',
                status: 'completed',
                documentId: 'ulid-1',
            }),
            'stocktake.submit',
        );
    });

    it('goods receipt: draft -> saveDraft, confirmed -> post (online-only)', () => {
        assert.equal(
            ops.resolveDocumentOperation({
                entity: 'goodsReceipt',
                status: 'draft',
                documentId: 'ulid-2',
            }),
            'goodsReceipt.saveDraft',
        );
        const posted = ops.resolveDocumentOperation({
            entity: 'goodsReceipt',
            status: 'confirmed',
            documentId: 'ulid-2',
        });
        assert.equal(posted, 'goodsReceipt.post');
        assert.equal(ops.canQueueOffline(posted), false);
    });

    it('posting GR offline diblokir, saveDraft diantrekan', () => {
        assert.equal(
            ops.resolveOperationRoute('goodsReceipt.post', false),
            'blocked',
        );
        assert.equal(
            ops.resolveOperationRoute('goodsReceipt.saveDraft', false),
            'queue',
        );
    });

    it('URL operasi memakai ULID dokumen (route key), bukan id numerik', () => {
        assert.equal(
            ops.buildOperationUrl(
                'stocktake.submit',
                '01HZXKQ8V3T5M7N9P1R3S5U7W9',
            ),
            '/api/inventory-stocktakes/01HZXKQ8V3T5M7N9P1R3S5U7W9',
        );
    });
});

describe('ringkasan status sinkron per dokumen (badge)', () => {
    const url = '/api/goods-receipts/01HZXKQ8V3T5M7N9P1R3S5U7W9';

    it('tanpa antrean untuk URL ini = none', () => {
        assert.equal(
            ops.summarizeSyncState(
                [{ url: '/api/other', status: 'pending' }],
                url,
            ),
            'none',
        );
    });

    it('pending dan syncing = pending', () => {
        assert.equal(
            ops.summarizeSyncState([{ url, status: 'syncing' }], url),
            'pending',
        );
    });

    it('konflik mengalahkan gagal dan pending', () => {
        assert.equal(
            ops.summarizeSyncState(
                [
                    { url, status: 'pending' },
                    { url, status: 'failed' },
                    { url, status: 'conflict' },
                ],
                url,
            ),
            'conflict',
        );
    });

    it('gagal mengalahkan pending', () => {
        assert.equal(
            ops.summarizeSyncState(
                [
                    { url, status: 'pending' },
                    { url, status: 'failed' },
                ],
                url,
            ),
            'failed',
        );
    });

    it('record synced tidak menampilkan badge', () => {
        assert.equal(
            ops.summarizeSyncState([{ url, status: 'synced' }], url),
            'none',
        );
    });
});

describe('body saveCounts (semantik replace backend)', () => {
    const line = (product_id, counted_quantity) => ({
        product_id,
        unit_id: 1,
        system_quantity: 10,
        counted_quantity,
        notes: null,
    });

    it('mengedit satu baris: seluruh daftar dikirim, baris lain tidak hilang', () => {
        const current = [line(1, 9), line(2, null), line(3, 4)];

        const body = ops.buildSaveCountsBody(
            current,
            line(2, 7),
            '2026-12-13T10:00:00Z',
        );

        assert.equal(body.items.length, 3);
        assert.deepEqual(
            body.items.map((i) => [i.product_id, i.counted_quantity]),
            [
                [1, 9],
                [2, 7],
                [3, 4],
            ],
        );
        assert.equal(body.expected_updated_at, '2026-12-13T10:00:00Z');
    });

    it('baris baru ditambahkan di akhir tanpa menghapus yang lama', () => {
        const body = ops.buildSaveCountsBody([line(1, 9)], line(5, 2), null);

        assert.deepEqual(
            body.items.map((i) => i.product_id),
            [1, 5],
        );
    });
});

describe('handler dialog hitungan baris (payload saveCounts)', () => {
    const formLine = (product_id, counted_quantity) => ({
        product_id: String(product_id),
        product_label: 'Produk',
        unit_id: '1',
        unit_label: 'Pcs',
        system_quantity: 10,
        counted_quantity,
        notes: '',
    });

    it('mengirim daftar gabungan (string id dinormalkan) + expected_updated_at', () => {
        const currentItems = [formLine(1, 9), formLine(2, 0), formLine(3, 4)];

        const payload = ops.buildStocktakeSaveCountsPayload(
            currentItems,
            formLine(2, 7),
            '2026-12-13T10:00:00Z',
        );

        assert.equal(payload.expected_updated_at, '2026-12-13T10:00:00Z');
        assert.deepEqual(
            payload.items.map((i) => [i.product_id, i.counted_quantity]),
            [
                [1, 9],
                [2, 7],
                [3, 4],
            ],
        );
        assert.equal(typeof payload.items[0].product_id, 'number');
        assert.equal(typeof payload.items[0].unit_id, 'number');
        assert.equal(payload.items[1].notes, '');
    });

    it('baris tanpa produk/satuan terpilih tidak dikirim (null)', () => {
        const incomplete = { ...formLine(1, 5), product_id: '' };

        assert.equal(
            ops.buildStocktakeSaveCountsPayload([], incomplete, null),
            null,
        );
    });

    it('counted_quantity kosong dikirim sebagai null, bukan 0', () => {
        const payload = ops.buildStocktakeSaveCountsPayload(
            [],
            formLine(4, undefined),
            null,
        );

        assert.equal(payload.items[0].counted_quantity, null);
    });
});

describe('urutan pengiriman dalam satu kelompok', () => {
    it('submit stocktake tertunda tetap setelah hitungan baris yang di-enqueue belakangan', () => {
        const queued = [
            { key: 'stocktake.submit', id: 'a' },
            { key: 'stocktake.saveCounts', id: 'b' },
            { key: 'stocktake.saveCounts', id: 'c' },
        ];

        const ordered = ops.orderOperations(queued).map((q) => q.id);

        assert.deepEqual(ordered, ['b', 'c', 'a']);
    });

    it('antar kelompok mempertahankan urutan enqueue', () => {
        const queued = [
            { key: 'goodsReceipt.saveDraft', id: 'g1' },
            { key: 'stocktake.submit', id: 's1' },
            { key: 'stocktake.saveCounts', id: 's2' },
            { key: 'goodsReceipt.saveDraft', id: 'g2' },
        ];

        const ordered = ops.orderOperations(queued).map((q) => q.id);

        assert.deepEqual(ordered, ['g1', 's2', 's1', 'g2']);
    });

    it('urutan stabil bila prioritas sama', () => {
        const queued = [
            { key: 'stocktake.saveCounts', id: 'x' },
            { key: 'stocktake.saveCounts', id: 'y' },
        ];

        assert.deepEqual(
            ops.orderOperations(queued).map((q) => q.id),
            ['x', 'y'],
        );
    });
});
