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

describe('pollAssistantStream (kontrak Retry-After F0b-2b)', () => {
    const realFetch = globalThis.fetch;
    const hadLocalStorage = 'localStorage' in globalThis;
    const realLocalStorage = globalThis.localStorage;

    before(() => {
        // buildHeaders membaca locale & token dari localStorage; di Node tidak ada.
        const store = new Map();
        globalThis.localStorage = {
            getItem: (key) => (store.has(key) ? store.get(key) : null),
            setItem: (key, value) => store.set(key, String(value)),
            removeItem: (key) => store.delete(key),
            clear: () => store.clear(),
        };
    });

    after(() => {
        globalThis.fetch = realFetch;
        if (hadLocalStorage) {
            globalThis.localStorage = realLocalStorage;
        } else {
            delete globalThis.localStorage;
        }
    });

    it('membaca Retry-After dan body stream apa adanya', async () => {
        const body = {
            message_ulid: '01JTESTULID000000000000000',
            status: 'running',
            content: null,
            finish_reason: null,
            error_code: null,
            tokens_in: null,
            tokens_out: null,
            tokens_estimated: false,
            last_seq: 2,
            events: [{ seq: 2, type: 'delta', data: { text: 'Halo' } }],
            finished: false,
        };

        globalThis.fetch = async (url) => {
            assert.match(
                String(url),
                /\/api\/assistant\/messages\/.+\/stream\?after=1$/,
            );

            return new Response(JSON.stringify(body), {
                status: 200,
                headers: {
                    'Retry-After': '1',
                    'Content-Type': 'application/json',
                },
            });
        };

        const { stream, retryAfterSeconds } =
            await apiModule.pollAssistantStream(body.message_ulid, 1);

        assert.equal(retryAfterSeconds, 1);
        assert.equal(stream.last_seq, 2);
        assert.equal(stream.finished, false);
        assert.equal(stream.events[0].data.text, 'Halo');
    });

    it('mengembalikan retryAfterSeconds null bila header tidak ada', async () => {
        globalThis.fetch = async () =>
            new Response(
                JSON.stringify({
                    message_ulid: 'x',
                    status: 'done',
                    content: 'ok',
                    finish_reason: 'stop',
                    error_code: null,
                    tokens_in: 1,
                    tokens_out: 1,
                    tokens_estimated: false,
                    last_seq: 3,
                    events: [],
                    finished: true,
                }),
                { status: 200 },
            );

        const { stream, retryAfterSeconds } =
            await apiModule.pollAssistantStream('x', 3);

        assert.equal(retryAfterSeconds, null);
        assert.equal(stream.finished, true);
    });

    it('melempar galat berisi error_code dan Retry-After untuk 429', async () => {
        globalThis.fetch = async () =>
            new Response(
                JSON.stringify({
                    message: 'Masih ada giliran Asisten yang berjalan.',
                    error_code: 'assistant.turn_in_progress',
                }),
                { status: 429, headers: { 'Retry-After': '7' } },
            );

        await assert.rejects(
            apiModule.pollAssistantStream('x', 0),
            (error) =>
                error.status === 429 &&
                error.code === 'assistant.turn_in_progress' &&
                error.retryAfterSeconds === 7,
        );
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
