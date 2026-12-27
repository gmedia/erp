import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'markdown-heading-slug-'));
const entryOut = join(outDir, 'markdown-heading-slug.mjs');

let slugFn;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            slug: 'resources/js/lib/markdown-heading-slug.ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    const mod = await import(pathToFileURL(entryOut).href);
    slugFn = mod.markdownHeadingSlug;
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('markdownHeadingSlug matches backend UserGuideController::headingSlug', () => {
    it('strips numeric heading prefixes like "1." and "2)"', () => {
        assert.equal(slugFn('4. Laporan Umur Piutang'), 'laporan-umur-piutang');
        assert.equal(slugFn('4. Uang Muka Pelanggan'), 'uang-muka-pelanggan');
        assert.equal(slugFn('2) Alur Persetujuan'), 'alur-persetujuan');
    });

    it('produces exact anchor slugs used by page-help-map', () => {
        assert.equal(slugFn('Laporan Neraca'), 'laporan-neraca');
        assert.equal(slugFn('Definisi Field Kustom'), 'definisi-field-kustom');
        assert.equal(slugFn('Pivot Builder'), 'pivot-builder');
    });

    it('replaces punctuation and non-ASCII runs with single hyphens and trims hyphens', () => {
        assert.equal(
            slugFn('Penjualan & Piutang (FAQ):'),
            'penjualan-piutang-faq',
        );
        assert.equal(slugFn('  --- Contoh  ---  '), 'contoh');
    });
});
