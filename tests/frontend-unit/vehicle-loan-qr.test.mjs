import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'vehicle-loan-qr-'));
const entryOut = join(outDir, 'vehicle-loan-qr.mjs');

let isLoopbackHttpUrl;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            qr: 'resources/js/lib/vehicle-loan-qr.ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    const mod = await import(pathToFileURL(entryOut).href);
    isLoopbackHttpUrl = mod.isLoopbackHttpUrl;
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('isLoopbackHttpUrl', () => {
    it('flags base URLs that only resolve on the server itself', () => {
        for (const base of [
            'http://localhost',
            'https://localhost/',
            'http://LOCALHOST:8082',
            'http://127.0.0.1:82',
            'https://127.0.0.1/erp',
            'http://[::1]',
            'http://[::1]:8000',
            '  http://localhost:82  ',
        ]) {
            assert.equal(isLoopbackHttpUrl(base), true, base);
        }
    });

    it('accepts public and LAN addresses, including look-alike hosts', () => {
        for (const base of [
            'https://erp.example.com',
            'http://192.168.1.10:82',
            'https://localhost.example.com',
            'https://example.com/?next=http://localhost',
            'http://127.0.0.1.example.com',
        ]) {
            assert.equal(isLoopbackHttpUrl(base), false, base);
        }
    });

    it('returns false for empty, non-http, and unparsable values', () => {
        for (const base of [
            '',
            '   ',
            null,
            undefined,
            'localhost:82',
            'ftp://localhost',
            'http://',
        ]) {
            assert.equal(isLoopbackHttpUrl(base), false, String(base));
        }
    });
});
