// Unit test verifikasi pindai picking (T5C1-PR6, #1319).
//
// Logika murni `verifyPickScan` membandingkan input pindai bin/SKU/lot dengan tugas
// sebelum request `confirm-pick` dikirim. Setiap test mandiri.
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
const outDir = mkdtempSync(join(tmpdir(), 'wms-scan-'));

let mod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            scan: 'resources/js/lib/wms-scan.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'scan.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const task = {
    source_bin: { code: 'A-01-01', barcode: 'BC-A0101' },
    product: { code: 'SKU-100' },
    lot: { lot_number: 'LOT-2027-01' },
};

describe('verifyPickScan', () => {
    it('menerima barcode bin tanpa membedakan huruf besar/kecil', () => {
        assert.deepEqual(
            mod.verifyPickScan(task, {
                binCode: 'bc-a0101',
                productCode: 'sku-100',
                lotNumber: 'lot-2027-01',
            }),
            { ok: true },
        );
    });

    it('menerima kode bin saat barcode tidak dipindai', () => {
        assert.deepEqual(
            mod.verifyPickScan(task, {
                binCode: 'A-01-01',
                productCode: 'SKU-100',
                lotNumber: 'LOT-2027-01',
            }),
            { ok: true },
        );
    });

    it('menolak bin yang tidak cocok', () => {
        assert.deepEqual(
            mod.verifyPickScan(task, {
                binCode: 'B-09-09',
                productCode: 'SKU-100',
                lotNumber: 'LOT-2027-01',
            }),
            { ok: false, error: 'bin' },
        );
    });

    it('menolak SKU yang tidak cocok', () => {
        assert.deepEqual(
            mod.verifyPickScan(task, {
                binCode: 'BC-A0101',
                productCode: 'SKU-999',
                lotNumber: 'LOT-2027-01',
            }),
            { ok: false, error: 'product' },
        );
    });

    it('menolak lot yang tidak cocok', () => {
        assert.deepEqual(
            mod.verifyPickScan(task, {
                binCode: 'BC-A0101',
                productCode: 'SKU-100',
                lotNumber: 'LOT-LAIN',
            }),
            { ok: false, error: 'lot' },
        );
    });

    it('mewajibkan input lot kosong untuk produk tanpa lot', () => {
        const nonLotTask = { ...task, lot: null };

        assert.deepEqual(
            mod.verifyPickScan(nonLotTask, {
                binCode: 'BC-A0101',
                productCode: 'SKU-100',
                lotNumber: 'LOT-2027-01',
            }),
            { ok: false, error: 'lot' },
        );

        assert.deepEqual(
            mod.verifyPickScan(nonLotTask, {
                binCode: 'BC-A0101',
                productCode: 'SKU-100',
                lotNumber: '',
            }),
            { ok: true },
        );
    });
});
