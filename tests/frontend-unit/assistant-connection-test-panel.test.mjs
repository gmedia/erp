// Unit test pemetaan error Uji Koneksi & Uji Coba Chat Asisten (#948).
//
// Panel memakai shadcn/React dan tidak punya runner DOM di repo ini, jadi hanya
// fungsi murni yang diuji di sini (pola sama dengan assistant-foundation.test.mjs).
// Rendering dan alur klik dicakup oleh E2E Playwright.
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
const outDir = mkdtempSync(join(tmpdir(), 'assistant-test-messages-'));

let messagesModule;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'assistant-test-messages': 'resources/js/lib/assistant-test-messages.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    messagesModule = await import(
        pathToFileURL(join(outDir, 'assistant-test-messages.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('assistantErrorMessageKey', () => {
    const keyOf = (code) => messagesModule.assistantErrorMessageKey(code);

    it('memetakan cloud_disabled ke panduan host privat dan ASSISTANT_ALLOW_CLOUD', () => {
        assert.equal(keyOf('assistant.cloud_disabled'), 'admin.assistant.test_error_cloud_disabled');
    });

    it('memetakan setiap kode stabil backend ke kunci terjemahannya', () => {
        assert.equal(keyOf('assistant.invalid_url'), 'admin.assistant.test_error_invalid_url');
        assert.equal(keyOf('assistant.http_error'), 'admin.assistant.test_error_http');
        assert.equal(keyOf('assistant.connection_error'), 'admin.assistant.test_error_connection');
        assert.equal(keyOf('assistant.invalid_response'), 'admin.assistant.test_error_invalid_response');
    });

    it('kode tidak dikenal atau kosong jatuh ke pesan umum, tidak pernah teks mentah', () => {
        assert.equal(keyOf('assistant.something_new'), 'admin.assistant.test_error_unknown');
        assert.equal(keyOf(''), 'admin.assistant.test_error_unknown');
        assert.equal(keyOf(null), 'admin.assistant.test_error_unknown');
        assert.equal(keyOf(undefined), 'admin.assistant.test_error_unknown');
    });
});
