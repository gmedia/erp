// Unit test gerbang produksi U6 dan kelayakan unduh batch Coretax (T1A-PR8, #986).
//
// Fungsi murni diuji di sini; rendering dan alur klik dicakup E2E Playwright.
// Setiap test membangun datanya sendiri (mandiri, tidak bergantung urutan).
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
const outDir = mkdtempSync(join(tmpdir(), 'coretax-batch-gate-'));

let gate;
let taxTypes;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'coretax-batch-gate': 'resources/js/components/coretax/coretaxBatchGate.ts',
            'tax-types': 'resources/js/types/tax.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    gate = await import(pathToFileURL(join(outDir, 'coretax-batch-gate.js')).href);
    taxTypes = await import(pathToFileURL(join(outDir, 'tax-types.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const completedProduction = (overrides = {}) => ({
    status: 'completed',
    has_file: true,
    is_simulation: false,
    consultant_signoff_ref: 'LIC-001',
    ...overrides,
});

describe('evaluateCoretaxBatchGate (gerbang U6 produksi, fail-closed)', () => {
    it('memaksa simulasi tanpa peringatan saat templat belum dipilih', () => {
        assert.deepEqual(gate.evaluateCoretaxBatchGate(null), {
            forceSimulation: true,
            requiresU6Warning: false,
        });
        assert.deepEqual(gate.evaluateCoretaxBatchGate(undefined), {
            forceSimulation: true,
            requiresU6Warning: false,
        });
    });

    it('memaksa simulasi dan menampilkan peringatan bila templat belum U6', () => {
        assert.deepEqual(
            gate.evaluateCoretaxBatchGate({ is_active: true, is_u6_approved: false }),
            { forceSimulation: true, requiresU6Warning: true },
        );
    });

    it('memaksa simulasi dan menampilkan peringatan bila templat nonaktif walau sudah U6', () => {
        assert.deepEqual(
            gate.evaluateCoretaxBatchGate({ is_active: false, is_u6_approved: true }),
            { forceSimulation: true, requiresU6Warning: true },
        );
    });

    it('memaksa simulasi dan menampilkan peringatan bila templat nonaktif dan belum U6', () => {
        assert.deepEqual(
            gate.evaluateCoretaxBatchGate({ is_active: false, is_u6_approved: false }),
            { forceSimulation: true, requiresU6Warning: true },
        );
    });

    it('membuka mode produksi hanya bila templat aktif dan sudah U6', () => {
        assert.deepEqual(
            gate.evaluateCoretaxBatchGate({ is_active: true, is_u6_approved: true }),
            { forceSimulation: false, requiresU6Warning: false },
        );
    });
});

describe('canDownloadCoretaxBatch (tombol unduh)', () => {
    it('aktif untuk batch simulasi yang selesai dan punya berkas', () => {
        assert.equal(
            gate.canDownloadCoretaxBatch(
                completedProduction({ is_simulation: true, consultant_signoff_ref: null }),
            ),
            true,
        );
    });

    it('aktif untuk batch produksi selesai yang punya berkas dan bukti U6', () => {
        assert.equal(gate.canDownloadCoretaxBatch(completedProduction()), true);
    });

    it('nonaktif bila batch belum selesai', () => {
        for (const status of ['queued', 'processing', 'failed']) {
            assert.equal(
                gate.canDownloadCoretaxBatch(completedProduction({ status })),
                false,
                `status ${status} seharusnya tidak dapat diunduh`,
            );
        }
    });

    it('nonaktif bila berkas belum ada (has_file false)', () => {
        assert.equal(
            gate.canDownloadCoretaxBatch(completedProduction({ has_file: false })),
            false,
        );
    });

    it('nonaktif untuk batch produksi tanpa bukti persetujuan U6', () => {
        assert.equal(
            gate.canDownloadCoretaxBatch(
                completedProduction({ consultant_signoff_ref: null }),
            ),
            false,
        );
    });
});

describe('canValidateCoretaxBatch & CORETAX_EXPORT_TYPES (termasuk PPN Digunggung)', () => {
    it('menyertakan vat_digunggung_xml dan vat_digunggung_csv di CORETAX_EXPORT_TYPES', () => {
        assert.ok(taxTypes.CORETAX_EXPORT_TYPES.includes('vat_digunggung_xml'));
        assert.ok(taxTypes.CORETAX_EXPORT_TYPES.includes('vat_digunggung_csv'));
    });

    it('mengaktifkan validasi XML untuk vat_digunggung_xml selesai yang lolos gerbang U6', () => {
        assert.equal(
            gate.canValidateCoretaxBatch(
                completedProduction({ export_type: 'vat_digunggung_xml' }),
            ),
            true,
        );
        assert.equal(
            gate.canValidateCoretaxBatch(
                completedProduction({
                    export_type: 'vat_digunggung_xml',
                    is_simulation: true,
                    consultant_signoff_ref: null,
                }),
            ),
            true,
        );
    });

    it('menonaktifkan validasi XML untuk vat_digunggung_csv atau batch produksi tanpa signoff U6', () => {
        assert.equal(
            gate.canValidateCoretaxBatch(
                completedProduction({ export_type: 'vat_digunggung_csv' }),
            ),
            false,
        );
        assert.equal(
            gate.canValidateCoretaxBatch(
                completedProduction({
                    export_type: 'vat_digunggung_xml',
                    consultant_signoff_ref: null,
                }),
            ),
            false,
        );
    });
});
