// Unit test parser GS1-128 TypeScript (T7C-PR3, #1583).
//
// Memverifikasi modul isomorphic `resources/js/components/wms/gs1-128.ts`
// terhadap golden corpus bersama `tests/Fixtures/wms/gs1-128-corpus.json`.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'gs1-128-'));
const corpus = JSON.parse(
    readFileSync(join(root, 'tests/Fixtures/wms/gs1-128-corpus.json'), 'utf8'),
);

let mod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            gs1: 'resources/js/components/wms/gs1-128.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'gs1.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('GS1-128 isomorphic parser', () => {
    it('mencocokkan seluruh golden corpus', () => {
        assert.ok(corpus.cases.length >= 12);

        for (const entry of corpus.cases) {
            assert.deepEqual(
                mod.parseGs1Barcode(entry.input),
                entry.expected,
                `case ${entry.name}`,
            );
            assert.equal(
                mod.isValidGs1Barcode(entry.input),
                entry.expected.valid,
                `valid flag ${entry.name}`,
            );
        }
    });

    it('menyediakan alias parse dan helper check digit/tanggal', () => {
        assert.equal(mod.parse, mod.parseGs1Barcode);
        assert.equal(mod.isValidGs1CheckDigit('08991234567891'), true);
        assert.equal(mod.isValidGs1CheckDigit('08991234567893'), false);
        assert.equal(mod.normalizeGtin14('8991234567891'), '08991234567891');
        assert.equal(mod.parseGs1Date('270200'), '2027-02-28');
        assert.equal(mod.parseGs1Date('280200'), '2028-02-29');
        assert.equal(mod.parseGs1Date('270229'), null);
    });
});
