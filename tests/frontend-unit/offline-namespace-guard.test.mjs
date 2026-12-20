// Unit test guard namespace offline (#1810).
//
// Membuktikan db.ts tetap fail-closed saat namespace belum terpasang, event perubahan namespace
// dikirim pada bind/unbind agar UI berhenti membaca antrean tanpa rejection tak tertangani, dan
// helper pembanding namespace/pesan galat bekerja ketat.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, beforeEach, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'offline-namespace-guard-'));

let session;
let dbMod;
let events = [];

before(async () => {
    await build({
        absWorkingDir: root,
        stdin: {
            contents: [
                "export * as session from './resources/js/lib/offline/session.ts';",
                "export * as db from './resources/js/lib/offline/db.ts';",
            ].join('\n'),
            resolveDir: root,
            loader: 'ts',
        },
        outfile: join(outDir, 'bundle.mjs'),
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
        // session.ts mengimpor crypto.ts yang menyentuh plugin Capacitor; stub agar Node bisa
        // memuat modul tanpa runtime browser. db.ts tetap memakai implementasi aslinya.
        plugins: [
            {
                name: 'browser-stubs',
                setup(b) {
                    b.onResolve({ filter: /^@capacitor\/core$/ }, () => ({
                        path: 'stub',
                        namespace: 'stub',
                    }));
                    b.onResolve(
                        { filter: /^@aparajita\/capacitor-secure-storage$/ },
                        () => ({ path: 'stub', namespace: 'stub' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                        contents:
                            'export const Capacitor = { isNativePlatform: () => false }; export const SecureStorage = {};',
                        loader: 'js',
                    }));
                },
            },
        ],
    });

    const bundle = await import(pathToFileURL(join(outDir, 'bundle.mjs')).href);
    session = bundle.session;
    dbMod = bundle.db;
});

after(() => {
    delete globalThis.window;
    delete globalThis.indexedDB;
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    dbMod.resetOfflineDbCacheForTests();
    events = [];
    globalThis.window = new EventTarget();
    globalThis.window.addEventListener(
        session.OFFLINE_NAMESPACE_CHANGED_EVENT,
        (event) => events.push(event),
    );
    globalThis.indexedDB = {
        open: () => {
            throw new Error('indexedDB.open should not be called');
        },
        deleteDatabase: () => {
            throw new Error('indexedDB.deleteDatabase should not be called');
        },
    };
});

describe('fail-closed db', () => {
    it('openOfflineDb menolak dengan offline_namespace_missing saat namespace null', async () => {
        let openCalls = 0;
        globalThis.indexedDB = {
            open: () => {
                openCalls += 1;
                throw new Error('unexpected');
            },
        };

        await assert.rejects(
            () => dbMod.openOfflineDb(),
            (error) => {
                assert.ok(error instanceof Error);
                assert.equal(error.message, 'offline_namespace_missing');
                return true;
            },
        );
        assert.equal(openCalls, 0);
    });
});

describe('bindOfflineNamespace', () => {
    it('mengirim event saat namespace berubah', () => {
        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 1 });
        assert.equal(events.length, 1);
        assert.equal(events[0].type, session.OFFLINE_NAMESPACE_CHANGED_EVENT);

        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 2 });
        assert.equal(events.length, 2);

        session.bindOfflineNamespace({ company: 'tenant-lain', userId: 2 });
        assert.equal(events.length, 3);
    });

    it('tidak mengirim event berulang untuk namespace identik', () => {
        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 7 });
        assert.equal(events.length, 1);

        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 7 });
        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 7 });
        assert.equal(events.length, 1);
    });
});

describe('unbindOfflineNamespace', () => {
    it('mengirim event sinkron sebelum penghapusan DB async selesai', async () => {
        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 3 });
        events.length = 0;

        let request = null;
        globalThis.indexedDB = {
            open: () => {
                throw new Error('indexedDB.open should not be called');
            },
            deleteDatabase: () => {
                request = { onsuccess: null, onerror: null, onblocked: null };
                return request;
            },
        };

        let resolved = false;
        const pending = session.unbindOfflineNamespace().then(() => {
            resolved = true;
        });

        assert.equal(events.length, 1);
        assert.equal(events[0].type, session.OFFLINE_NAMESPACE_CHANGED_EVENT);
        assert.equal(dbMod.getOfflineNamespace(), null);
        assert.ok(request, 'deleteDatabase harus dipanggil');
        assert.equal(resolved, false);

        request.onsuccess?.();
        await pending;
        assert.equal(resolved, true);
    });

    it('tetap mengirim event meski penghapusan DB gagal', async () => {
        session.bindOfflineNamespace({ company: 'tenant-contoh', userId: 4 });
        events.length = 0;

        const request = {
            onsuccess: null,
            onerror: null,
            onblocked: null,
            error: new Error('delete failed'),
        };
        globalThis.indexedDB = {
            open: () => {
                throw new Error('indexedDB.open should not be called');
            },
            deleteDatabase: () => request,
        };

        const pending = session.unbindOfflineNamespace();
        assert.equal(events.length, 1);
        const rejection = assert.rejects(pending, /delete failed/);
        request.onerror?.();
        await rejection;
    });
});

describe('isOfflineNamespaceMissingError', () => {
    it('true hanya untuk Error offline_namespace_missing', () => {
        assert.equal(
            session.isOfflineNamespaceMissingError(
                new Error('offline_namespace_missing'),
            ),
            true,
        );
        assert.equal(
            session.isOfflineNamespaceMissingError(
                new Error('offline_namespace_missing '),
            ),
            false,
        );
        assert.equal(
            session.isOfflineNamespaceMissingError(new Error('other')),
            false,
        );
        assert.equal(
            session.isOfflineNamespaceMissingError('offline_namespace_missing'),
            false,
        );
        assert.equal(
            session.isOfflineNamespaceMissingError({
                message: 'offline_namespace_missing',
            }),
            false,
        );
        assert.equal(session.isOfflineNamespaceMissingError(null), false);
        assert.equal(session.isOfflineNamespaceMissingError(undefined), false);
    });
});

describe('isSameOfflineNamespace', () => {
    it('membandingkan company dan userId secara ketat', () => {
        const base = { company: 'tenant-contoh', userId: 1 };

        assert.equal(
            session.isSameOfflineNamespace(base, {
                company: 'tenant-contoh',
                userId: 1,
            }),
            true,
        );
        assert.equal(
            session.isSameOfflineNamespace(base, {
                company: 'tenant-contoh',
                userId: 2,
            }),
            false,
        );
        assert.equal(
            session.isSameOfflineNamespace(base, {
                company: 'tenant-lain',
                userId: 1,
            }),
            false,
        );
        assert.equal(
            session.isSameOfflineNamespace(base, {
                company: 'tenant-contoh',
                userId: '1',
            }),
            false,
        );
        assert.equal(session.isSameOfflineNamespace(null, null), true);
        assert.equal(session.isSameOfflineNamespace(base, null), false);
        assert.equal(session.isSameOfflineNamespace(null, base), false);
    });
});

describe('subscribeOfflineNamespaceChanged', () => {
    it('berlangganan event dan berhenti setelah cleanup', () => {
        let calls = 0;
        const unsubscribe = session.subscribeOfflineNamespaceChanged(() => {
            calls += 1;
        });

        session.notifyOfflineNamespaceChanged();
        assert.equal(calls, 1);

        unsubscribe();
        session.notifyOfflineNamespaceChanged();
        assert.equal(calls, 1);
    });
});

describe('notifyOfflineNamespaceChanged', () => {
    it('tidak melempar saat window tidak tersedia', () => {
        const originalWindow = globalThis.window;
        delete globalThis.window;
        try {
            assert.doesNotThrow(() => session.notifyOfflineNamespaceChanged());
        } finally {
            globalThis.window = originalWindow;
        }
    });
});
