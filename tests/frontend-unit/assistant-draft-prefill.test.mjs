// Unit test helper prefill draf Asisten AI (F2, #1026) dan parser SSE CRLF.
//
// Berkas TypeScript dibundel dengan esbuild lalu diuji dengan `node:test`
// bawaan Node (pola sama dengan assistant-foundation.test.mjs).
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, afterEach, before, beforeEach, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'assistant-draft-prefill-'));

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

let prefill;
let api;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'assistant-draft-prefill':
                'resources/js/lib/assistant-draft-prefill.ts',
            'assistant-api': 'resources/js/lib/assistant-api.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        plugins: [nativeStubPlugin],
        define: { 'import.meta.env': '{}' },
        logLevel: 'silent',
    });

    prefill = await import(
        pathToFileURL(join(outDir, 'assistant-draft-prefill.js')).href
    );
    api = await import(pathToFileURL(join(outDir, 'assistant-api.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

class MemoryStorage {
    constructor() {
        this.map = new Map();
    }
    getItem(key) {
        return this.map.has(key) ? this.map.get(key) : null;
    }
    setItem(key, value) {
        this.map.set(key, String(value));
    }
    removeItem(key) {
        this.map.delete(key);
    }
}

const PURCHASE_ACTION = {
    type: 'purchase_request',
    title: 'Draf uji',
    target_route: '/purchase-requests',
    prefill: { notes: 'Catatan uji', items: [] },
    summary_lines: ['Prioritas: Tinggi'],
    warnings: ['Cabang belum dipilih.'],
};

const LOAN_ACTION = {
    type: 'vehicle_loan',
    title: 'Draf kendaraan',
    target_route: '/vehicle-loans/request',
    prefill: { purpose: 'Kunjungan uji' },
    summary_lines: [],
    warnings: [],
};

describe('parseAssistantDraftAction (whitelist & pemetaan 1:1)', () => {
    it('menerima item dengan tipe dan rute yang cocok', () => {
        assert.notEqual(
            prefill.parseAssistantDraftAction(PURCHASE_ACTION),
            null,
        );
    });

    it('menolak rute yang tidak sesuai tipe (open redirect / salah pemetaan)', () => {
        const mismatched = {
            ...PURCHASE_ACTION,
            target_route: '/vehicle-loans/request',
        };
        assert.equal(prefill.parseAssistantDraftAction(mismatched), null);
    });

    it('menolak URL eksternal atau rute di luar whitelist', () => {
        const external = {
            ...PURCHASE_ACTION,
            target_route: 'https://evil.example.com',
        };
        assert.equal(prefill.parseAssistantDraftAction(external), null);
    });

    it('menerima payload parsial tanpa product_id dan mempertahankan warnings jumlah', () => {
        const partial = {
            ...PURCHASE_ACTION,
            prefill: {
                department_id: null,
                priority: 'normal',
                items: [],
            },
            summary_lines: [
                'Prioritas: normal',
                'Item 1: produk "printer" belum dipilih (jumlah diminta: 5)',
            ],
            warnings: [
                'Item 1: produk "printer" tidak cocok persis; kandidat terdekat "OS-ATK-002 Tinta Printer Hitam 003". Pilih produk di formulir. Jumlah diminta: 5.',
            ],
        };

        const parsed = prefill.parseAssistantDraftAction(partial);
        assert.notEqual(parsed, null);
        assert.deepEqual(parsed.prefill.items, []);
        assert.deepEqual(prefill.prefillArray(parsed.prefill.items), []);
        assert.equal(prefill.prefillId(null), '');
        assert.equal(prefill.prefillNumber(5), 5);
        assert.equal(parsed.warnings.length, 1);

        const storage = new MemoryStorage();
        globalThis.window = {
            sessionStorage: storage,
            dispatchEvent: () => true,
        };
        try {
            assert.equal(
                prefill.saveAssistantDraftPrefill(partial, 5000),
                true,
            );
            const consumed = prefill.consumeAssistantDraftPrefill(
                'purchase_request',
                5000,
            );
            assert.deepEqual(consumed?.warnings, partial.warnings);
            assert.deepEqual(consumed?.summary_lines, partial.summary_lines);
            assert.deepEqual(consumed?.prefill.items, []);
        } finally {
            delete globalThis.window;
        }
    });

    it('menolak tipe tidak dikenal dan bentuk yang cacat', () => {
        assert.equal(
            prefill.parseAssistantDraftAction({
                ...PURCHASE_ACTION,
                type: 'unknown',
            }),
            null,
        );
        assert.equal(
            prefill.parseAssistantDraftAction({
                ...PURCHASE_ACTION,
                warnings: 'x',
            }),
            null,
        );
        assert.equal(prefill.parseAssistantDraftAction(null), null);
    });
});

describe('prefillNumber', () => {
    it('mengembalikan angka finite, fallback untuk NaN/Infinity/non-angka', () => {
        assert.equal(prefill.prefillNumber(5), 5);
        assert.equal(prefill.prefillNumber('7.5'), 7.5);
        assert.equal(prefill.prefillNumber(Number.NaN), 0);
        assert.equal(prefill.prefillNumber(Number.POSITIVE_INFINITY, 3), 3);
        assert.equal(prefill.prefillNumber('abc', 9), 9);
        assert.equal(prefill.prefillNumber(undefined), 0);
    });
});

describe('save/consume draf (sessionStorage, TTL, one-shot)', () => {
    let storage;

    beforeEach(() => {
        storage = new MemoryStorage();
        globalThis.window = {
            sessionStorage: storage,
            dispatchEvent: () => true,
        };
    });

    afterEach(() => {
        delete globalThis.window;
    });

    it('save lalu consume mengembalikan item, dan kedua kali tidak ada lagi (one-shot)', () => {
        assert.equal(
            prefill.saveAssistantDraftPrefill(PURCHASE_ACTION, 1000),
            true,
        );
        const first = prefill.consumeAssistantDraftPrefill(
            'purchase_request',
            1000,
        );
        assert.equal(first?.title, 'Draf uji');
        assert.equal(
            prefill.consumeAssistantDraftPrefill('purchase_request', 1000),
            null,
        );
    });

    it('payload kedaluwarsa (lebih dari TTL) dibuang tanpa dipakai', () => {
        prefill.saveAssistantDraftPrefill(PURCHASE_ACTION, 1000);
        const late = 1000 + prefill.ASSISTANT_DRAFT_PREFILL_TTL_MS + 1;
        assert.equal(
            prefill.consumeAssistantDraftPrefill('purchase_request', late),
            null,
        );
        assert.equal(
            storage.getItem('assistant-draft-prefill:purchase_request'),
            null,
        );
    });

    it('JSON cacat dibuang dan mengembalikan null', () => {
        storage.setItem(
            'assistant-draft-prefill:purchase_request',
            '{bukan json',
        );
        assert.equal(
            prefill.consumeAssistantDraftPrefill('purchase_request', 1000),
            null,
        );
        assert.equal(
            storage.getItem('assistant-draft-prefill:purchase_request'),
            null,
        );
    });

    it('slot tipe lain tidak ikut terkonsumsi', () => {
        prefill.saveAssistantDraftPrefill(LOAN_ACTION, 1000);
        assert.equal(
            prefill.consumeAssistantDraftPrefill('purchase_request', 1000),
            null,
        );
        assert.equal(
            prefill.consumeAssistantDraftPrefill('vehicle_loan', 1000)?.title,
            'Draf kendaraan',
        );
    });

    it('error storage tidak melempar exception (mengembalikan null)', () => {
        globalThis.window = {
            sessionStorage: {
                getItem() {
                    throw new Error('denied');
                },
                removeItem() {},
            },
            dispatchEvent: () => true,
        };
        assert.equal(
            prefill.consumeAssistantDraftPrefill('purchase_request', 1000),
            null,
        );
    });

    it('save menolak item yang tidak valid', () => {
        assert.equal(
            prefill.saveAssistantDraftPrefill(
                { ...PURCHASE_ACTION, target_route: '/x' },
                1000,
            ),
            false,
        );
    });
});

function sseResponse(body) {
    const encoder = new TextEncoder();
    const chunks = Array.isArray(body) ? body : [body];
    let index = 0;

    return new Response(
        new ReadableStream({
            pull(controller) {
                if (index >= chunks.length) {
                    controller.close();
                    return;
                }
                controller.enqueue(encoder.encode(chunks[index]));
                index += 1;
            },
        }),
        { status: 200, headers: { 'Content-Type': 'text/event-stream' } },
    );
}

function conversationResponse(status = 'done') {
    return new Response(
        JSON.stringify({
            conversation: { ulid: 'c' },
            messages: [
                {
                    ulid: 'm',
                    status,
                    content: 'ok',
                    finish_reason: 'stop',
                    error_code: null,
                    draft_actions: [],
                },
            ],
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } },
    );
}

describe('streamAssistantMessage: CRLF dan EOF', () => {
    let originalFetch;

    beforeEach(() => {
        originalFetch = globalThis.fetch;
        globalThis.window = {
            sessionStorage: new MemoryStorage(),
            dispatchEvent: () => true,
        };
        globalThis.localStorage = new MemoryStorage();
    });

    afterEach(() => {
        globalThis.fetch = originalFetch;
        delete globalThis.window;
        delete globalThis.localStorage;
    });

    it('mem-parse frame berakhir CRLF dan menganggap done', async () => {
        const events = [];
        let finished = null;
        const sse = [
            'id: 1\r\nevent: started\r\ndata: {"seq":1}\r\n\r\n',
            'id: 2\r\nevent: done\r\ndata: {"status":"done","content":"ok","finish_reason":"stop","error_code":null}\r\n\r\n',
        ];

        globalThis.fetch = async (url) => {
            if (String(url).includes('/stream')) {
                return sseResponse(sse);
            }
            return conversationResponse();
        };

        await api.streamAssistantMessage(
            'm',
            'c',
            {
                onEvent: (event) => events.push(event.type),
                onFinished: (result) => {
                    finished = result;
                },
            },
            new AbortController().signal,
        );

        assert.deepEqual(events, ['started']);
        assert.equal(finished?.status, 'done');
        assert.equal(finished?.source, 'sse');
    });

    it('frame terakhir tanpa boundary penutup tetap diproses saat EOF', async () => {
        const events = [];
        let finished = null;

        globalThis.fetch = async (url) => {
            if (String(url).includes('/stream')) {
                return sseResponse([
                    'id: 1\nevent: started\ndata: {"seq":1}\n\n',
                    'id: 2\nevent: done\ndata: {"status":"done","content":"ok","finish_reason":"stop","error_code":null}',
                ]);
            }
            return conversationResponse();
        };

        await api.streamAssistantMessage(
            'm',
            'c',
            {
                onEvent: (event) => events.push(event.type),
                onFinished: (result) => {
                    finished = result;
                },
            },
            new AbortController().signal,
        );

        assert.deepEqual(events, ['started']);
        assert.equal(finished?.status, 'done');
    });

    it('CRLF yang terbelah lintas chunk tetap dinormalisasi', async () => {
        let finished = null;
        globalThis.fetch = async (url) => {
            if (String(url).includes('/stream')) {
                return sseResponse([
                    'id: 1\r\nevent: done\r\ndata: {"status":"done","content":"ok","finish_reason":"stop","error_code":null}\r',
                    '\n\r\n',
                ]);
            }
            return conversationResponse();
        };

        await api.streamAssistantMessage(
            'm',
            'c',
            {
                onFinished: (result) => {
                    finished = result;
                },
            },
            new AbortController().signal,
        );

        assert.equal(finished?.status, 'done');
    });
});
