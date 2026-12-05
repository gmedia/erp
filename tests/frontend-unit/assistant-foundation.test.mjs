// Unit test fondasi frontend Asisten AI (#922).
//
// Repo tidak memiliki runner test frontend, jadi berkas TypeScript dibundel
// dengan esbuild (sudah tersedia sebagai dependency Vite) lalu diuji dengan
// `node:test` bawaan Node. Tidak ada dependency baru.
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
const outDir = mkdtempSync(join(tmpdir(), 'assistant-foundation-'));

const NATIVE_STUB_MODULES = /^(@capacitor\/|@aparajita\/)/;

const nativeStubPlugin = {
    name: 'native-stub',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: NATIVE_STUB_MODULES }, (args) => ({
            path: args.path,
            namespace: 'native-stub',
        }));
        pluginBuild.onLoad({ filter: /.*/, namespace: 'native-stub' }, () => ({
            contents:
                'export const Capacitor = { isNativePlatform: () => false };' +
                'export const SecureStorage = {' +
                '  setKeyPrefix: async () => {}, get: async () => null,' +
                '  set: async () => {}, remove: async () => {} };',
            loader: 'js',
        }));
    },
};

let urlModule;
let apiModule;

before(async () => {
    const entries = {
        'assistant-url': 'resources/js/lib/assistant-url.ts',
        'assistant-api': 'resources/js/lib/assistant-api.ts',
    };

    await build({
        absWorkingDir: root,
        entryPoints: Object.values(entries),
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        // token-storage menarik plugin native Capacitor yang hanya berjalan di
        // perangkat. Di Node, stub-kan agar bundel tetap murni; fungsi yang
        // diuji (URL & backoff) tidak menyentuh token.
        plugins: [nativeStubPlugin],
        // Vite menyuntikkan import.meta.env saat build; di Node tidak ada.
        define: { 'import.meta.env': '{}' },
        logLevel: 'silent',
    });

    urlModule = await import(
        pathToFileURL(join(outDir, 'assistant-url.js')).href
    );
    apiModule = await import(
        pathToFileURL(join(outDir, 'assistant-api.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('sanitizeAssistantUrl', () => {
    const sanitize = (url) => urlModule.sanitizeAssistantUrl(url);

    it('mengizinkan path internal SPA dengan query dan anchor', () => {
        assert.equal(
            sanitize('/vehicle-loans?status=pickup_done&branch_id=1#top'),
            '/vehicle-loans?status=pickup_done&branch_id=1#top',
        );
        assert.equal(
            sanitize('/user-guide?slug=assets#section_1'),
            '/user-guide?slug=assets#section_1',
        );
    });

    it('memangkas spasi di tepi sebelum validasi', () => {
        assert.equal(sanitize('  /dashboard  '), '/dashboard');
    });

    it('menolak skema eksternal', () => {
        assert.equal(sanitize('https://example.com'), null);
        assert.equal(sanitize('http://localhost'), null);
        assert.equal(sanitize('javascript:alert(1)'), null);
        assert.equal(sanitize('data:text/html,hi'), null);
    });

    it('menolak protocol-relative //', () => {
        assert.equal(sanitize('//evil.com/x'), null);
    });

    it('menolak backslash, spasi di tengah, dan karakter kontrol', () => {
        assert.equal(sanitize('/a\\b'), null);
        assert.equal(sanitize('/a b'), null);
        assert.equal(sanitize('/a\nb'), null);
        assert.equal(sanitize('/a\tb'), null);
    });

    it('menolak string kosong dan tanpa slash awal', () => {
        assert.equal(sanitize(''), null);
        assert.equal(sanitize('   '), null);
        assert.equal(sanitize('vehicle-loans'), null);
    });
});

describe('assistantMarkdownUrlTransform', () => {
    it('mengembalikan URL aman apa adanya', () => {
        assert.equal(
            urlModule.assistantMarkdownUrlTransform('/vehicle-loans?x=1'),
            '/vehicle-loans?x=1',
        );
    });

    it('mengembalikan string kosong untuk URL berbahaya', () => {
        assert.equal(
            urlModule.assistantMarkdownUrlTransform('javascript:alert(1)'),
            '',
        );
        assert.equal(urlModule.assistantMarkdownUrlTransform('//evil.com'), '');
    });
});

describe('computeAssistantPollDelayMs', () => {
    const delay = (elapsed, retry) =>
        apiModule.computeAssistantPollDelayMs(elapsed, retry);

    it('memakai tahap 1000 ms selama 15 dtk pertama', () => {
        assert.equal(delay(0), 1000);
        assert.equal(delay(14999), 1000);
    });

    it('naik ke 2000 ms mulai 15 dtk hingga sebelum 45 dtk', () => {
        assert.equal(delay(15000), 2000);
        assert.equal(delay(44999), 2000);
    });

    it('memakai 3000 ms mulai 45 dtk', () => {
        assert.equal(delay(45000), 3000);
        assert.equal(delay(600000), 3000);
    });

    it('menghormati Retry-After bila lebih besar dari tahap dasar', () => {
        assert.equal(delay(0, 5), 5000);
        assert.equal(delay(50000, 5), 5000);
    });

    it('mengabaikan Retry-After yang tidak positif atau kosong', () => {
        assert.equal(delay(0, 0), 1000);
        assert.equal(delay(0, null), 1000);
        assert.equal(delay(0, undefined), 1000);
    });

    it('tidak mengecilkan tahap dasar oleh Retry-After kecil', () => {
        assert.equal(delay(50000, 1), 3000);
    });
});
