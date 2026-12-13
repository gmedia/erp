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
