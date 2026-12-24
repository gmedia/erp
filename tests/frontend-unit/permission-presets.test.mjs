// Unit test helper murni paket izin (#2039): ringkasan penerapan preset dan saran kode preset.
//
// Modul `permissionPresets.ts` dibundel dengan esbuild lalu diuji dengan `node:test`
// (pola sama dengan test frontend-unit lain). Dialog dan tab dicakup E2E Playwright.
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
const outDir = mkdtempSync(join(tmpdir(), 'permission-presets-'));

let mod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            presets: 'resources/js/utils/permissionPresets.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'presets.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const sorted = (ids) => [...ids].sort((a, b) => a - b);

const summarize = (current, preset, mode) => {
    const summary = mod.summarizePresetApplication(current, preset, mode);

    return Object.fromEntries(
        Object.entries(summary).map(([key, ids]) => [key, sorted(ids)]),
    );
};

describe('summarizePresetApplication', () => {
    it('merge menambah izin preset tanpa mencabut apa pun', () => {
        assert.deepEqual(summarize([1, 2, 3], [3, 4, 5], 'merge'), {
            added: [4, 5],
            removed: [],
            unchanged: [3],
            result: [1, 2, 3, 4, 5],
        });
    });

    it('replace menjadikan izin persis sama dengan preset', () => {
        assert.deepEqual(summarize([1, 2, 3], [3, 4, 5], 'replace'), {
            added: [4, 5],
            removed: [1, 2],
            unchanged: [3],
            result: [3, 4, 5],
        });
    });

    it('karyawan tanpa izin menerima seluruh preset pada kedua mode', () => {
        for (const mode of ['merge', 'replace']) {
            assert.deepEqual(summarize([], [2, 1], mode), {
                added: [1, 2],
                removed: [],
                unchanged: [],
                result: [1, 2],
            });
        }
    });

    it('tidak mengubah apa pun bila izin sudah sama persis', () => {
        assert.deepEqual(summarize([1, 2], [2, 1], 'replace'), {
            added: [],
            removed: [],
            unchanged: [1, 2],
            result: [1, 2],
        });
    });

    it('menghitung id ganda sekali saja', () => {
        assert.deepEqual(summarize([1, 1, 2], [2, 2, 3, 3], 'merge'), {
            added: [3],
            removed: [],
            unchanged: [2],
            result: [1, 2, 3],
        });
    });

    it('tidak memutasi array masukan', () => {
        const current = [3, 1];
        const preset = [2];

        mod.summarizePresetApplication(current, preset, 'merge');

        assert.deepEqual(current, [3, 1]);
        assert.deepEqual(preset, [2]);
    });
});

describe('haveSamePermissionIds', () => {
    it('mengabaikan urutan dan duplikat', () => {
        assert.equal(mod.haveSamePermissionIds([1, 2, 3], [3, 2, 1]), true);
        assert.equal(mod.haveSamePermissionIds([1, 1, 2], [2, 1]), true);
        assert.equal(mod.haveSamePermissionIds([], []), true);
    });

    it('membedakan izin yang ditambah, dicabut, atau ditukar', () => {
        assert.equal(mod.haveSamePermissionIds([1, 2], [1, 2, 3]), false);
        assert.equal(mod.haveSamePermissionIds([1, 2], [1]), false);
        assert.equal(mod.haveSamePermissionIds([1, 2], [1, 3]), false);
    });
});

describe('presetCodeFromName', () => {
    it('mengubah nama menjadi kode huruf kecil dengan garis bawah', () => {
        assert.equal(mod.presetCodeFromName('Staf Keuangan'), 'staf_keuangan');
        assert.equal(
            mod.presetCodeFromName('  Sales & Marketing (Lv. 2) '),
            'sales_marketing_lv_2',
        );
        assert.equal(
            mod.presetCodeFromName('__Gudang__Utama__'),
            'gudang_utama',
        );
    });

    it('membuang diakritik', () => {
        assert.equal(
            mod.presetCodeFromName('Résumé Éditeur'),
            'resume_editeur',
        );
    });

    it('mengembalikan string kosong bila tidak ada karakter yang bisa dipakai', () => {
        assert.equal(mod.presetCodeFromName(''), '');
        assert.equal(mod.presetCodeFromName(' -- !! '), '');
    });

    it('memotong pada 64 karakter tanpa garis bawah di ujung', () => {
        assert.equal(mod.presetCodeFromName('a'.repeat(80)), 'a'.repeat(64));
        assert.equal(
            mod.presetCodeFromName(`${'a'.repeat(63)} bb`),
            'a'.repeat(63),
        );
    });

    it('selalu menghasilkan kode yang lolos pola kode preset', () => {
        for (const name of ['Keuangan', 'HR — Payroll', 'PT. 123 / Ünit']) {
            assert.match(mod.presetCodeFromName(name), mod.PRESET_CODE_PATTERN);
        }
    });
});
