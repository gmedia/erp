// Unit test hook redirect numerik -> ULID kanonis (T5A-PR1, #1194 / #817).
//
// Logika keputusan diuji lewat fungsi murni `resolveCanonicalUlidPath`;
// efek `navigate(..., { replace: true })` memakai react-router (dicakup E2E per halaman).
// Setiap test mandiri.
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
const outDir = mkdtempSync(join(tmpdir(), 'canonical-ulid-'));
const ULID = '01HZX3Q8M5N7R2T4V6W9Y0ABCD';
const build_ = (ulid) => `/assets/${ulid}`;

let mod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            hook: 'resources/js/hooks/useCanonicalUlidRedirect.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'hook.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('resolveCanonicalUlidPath', () => {
    it('param numerik + ULID valid => path kanonis', () => {
        assert.equal(
            mod.resolveCanonicalUlidPath('12', ULID, build_),
            `/assets/${ULID}`,
        );
    });

    it('param sudah ULID => tidak redirect', () => {
        assert.equal(mod.resolveCanonicalUlidPath(ULID, ULID, build_), null);
    });

    it('ULID belum ter-resolve atau param kosong => tidak redirect', () => {
        assert.equal(mod.resolveCanonicalUlidPath('12', undefined, build_), null);
        assert.equal(mod.resolveCanonicalUlidPath(undefined, ULID, build_), null);
    });

    it('ULID tidak valid (bukan 26 karakter Crockford) => tidak redirect', () => {
        assert.equal(mod.resolveCanonicalUlidPath('12', 'abc', build_), null);
        assert.equal(
            mod.resolveCanonicalUlidPath('12', 'U'.repeat(26), build_),
            null,
        );
    });

    it('param non-numerik campuran => tidak redirect', () => {
        assert.equal(mod.resolveCanonicalUlidPath('12abc', ULID, build_), null);
    });
});
