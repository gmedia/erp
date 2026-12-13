// Unit test antrean offline (T5C2-PR1, #1368).
//
// Menguji logika murni: format ULID, backoff eksponensial, dan klasifikasi status HTTP ke
// tindakan antrean. Modul yang menyentuh IndexedDB/Capacitor tidak di-import di sini.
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
const outDir = mkdtempSync(join(tmpdir(), 'offline-sync-'));

let ulidMod;
let queueMod;
let replayMod;
let dbMod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            ulid: 'resources/js/lib/offline/ulid.ts',
            queue: 'resources/js/lib/offline/queue.ts',
            replay: 'resources/js/lib/offline/replay.ts',
            db: 'resources/js/lib/offline/db.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
        // Modul queue/replay mengimpor db/crypto (IndexedDB, Capacitor). Stub ringan agar Node
        // bisa memuat logika murni tanpa runtime browser.
        plugins: [
            {
                name: 'browser-stubs',
                setup(build) {
                    build.onResolve({ filter: /^@capacitor\/core$/ }, () => ({
                        path: 'stub',
                        namespace: 'stub',
                    }));
                    build.onResolve(
                        { filter: /^@aparajita\/capacitor-secure-storage$/ },
                        () => ({
                            path: 'stub',
                            namespace: 'stub',
                        }),
                    );
                    build.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                        contents:
                            'export const Capacitor = { isNativePlatform: () => false }; export const SecureStorage = {};',
                        loader: 'js',
                    }));
                },
            },
        ],
    });

    ulidMod = await import(pathToFileURL(join(outDir, 'ulid.js')).href);
    queueMod = await import(pathToFileURL(join(outDir, 'queue.js')).href);
    replayMod = await import(pathToFileURL(join(outDir, 'replay.js')).href);
    dbMod = await import(pathToFileURL(join(outDir, 'db.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const ULID_PATTERN = /^[0-9A-HJKMNP-TV-Z]{26}$/;

describe('ulid', () => {
    it('menghasilkan 26 karakter Crockford base32 (kompatibel Str::isUlid)', () => {
        for (let i = 0; i < 50; i++) {
            assert.match(ulidMod.ulid(), ULID_PATTERN);
        }
    });

    it('karakter waktu di awal ULID mengikuti urutan waktu', () => {
        const earlier = ulidMod.ulid(1_700_000_000_000);
        const later = ulidMod.ulid(1_800_000_000_000);

        assert.ok(earlier.slice(0, 10) < later.slice(0, 10));
    });

    it('dua ULID pada waktu sama tetap berbeda (bagian acak)', () => {
        const seen = new Set();
        for (let i = 0; i < 200; i++) {
            seen.add(ulidMod.ulid(1_700_000_000_000));
        }

        assert.equal(seen.size, 200);
    });
});

describe('backoffDelayMs', () => {
    it('tumbuh eksponensial mulai 2 detik', () => {
        assert.equal(queueMod.backoffDelayMs(1), 2000);
        assert.equal(queueMod.backoffDelayMs(2), 4000);
        assert.equal(queueMod.backoffDelayMs(3), 8000);
    });

    it('dibatasi MAX_BACKOFF_MS', () => {
        assert.equal(queueMod.backoffDelayMs(50), queueMod.MAX_BACKOFF_MS);
    });
});

describe('classifyStatus', () => {
    it('2xx -> synced', () => {
        assert.equal(replayMod.classifyStatus(200), 'synced');
        assert.equal(replayMod.classifyStatus(201), 'synced');
    });

    it('409 -> conflict (payload dipertahankan, bukan retry otomatis)', () => {
        assert.equal(replayMod.classifyStatus(409), 'conflict');
    });

    it('4xx lain -> failed (tanpa retry tanpa batas)', () => {
        assert.equal(replayMod.classifyStatus(400), 'failed');
        assert.equal(replayMod.classifyStatus(403), 'failed');
        assert.equal(replayMod.classifyStatus(422), 'failed');
    });

    it('429 dan 5xx -> retry dengan backoff', () => {
        assert.equal(replayMod.classifyStatus(429), 'retry');
        assert.equal(replayMod.classifyStatus(500), 'retry');
        assert.equal(replayMod.classifyStatus(503), 'retry');
    });

    it('IDEMPOTENCY_HEADER adalah Idempotency-Key', () => {
        assert.equal(replayMod.IDEMPOTENCY_HEADER, 'Idempotency-Key');
    });
});

describe('isDue', () => {
    const base = { status: 'pending', nextAttemptAt: 1000 };

    it('record pending yang sudah lewat jadwal jatuh tempo', () => {
        assert.equal(queueMod.isDue(base, 1000), true);
    });

    it('record yang masih dalam backoff belum jatuh tempo', () => {
        assert.equal(queueMod.isDue(base, 999), false);
    });

    it('conflict dan failed tidak pernah jatuh tempo otomatis', () => {
        assert.equal(
            queueMod.isDue({ ...base, status: 'conflict' }, 99999),
            false,
        );
        assert.equal(
            queueMod.isDue({ ...base, status: 'failed' }, 99999),
            false,
        );
    });
});

describe('namespace IndexedDB per perusahaan + user (finding 6)', () => {
    it('nama DB berbeda untuk user berbeda pada perusahaan sama', () => {
        const a = dbMod.namespaceDbName({ company: 'PT Contoh', userId: 1 });
        const b = dbMod.namespaceDbName({ company: 'PT Contoh', userId: 2 });

        assert.notEqual(a, b);
    });

    it('nama DB berbeda untuk perusahaan berbeda pada user sama', () => {
        const a = dbMod.namespaceDbName({ company: 'perusahaan-a', userId: 7 });
        const b = dbMod.namespaceDbName({ company: 'perusahaan-b', userId: 7 });

        assert.notEqual(a, b);
    });

    it('nama perusahaan di-encode sehingga pemisah ":" tidak bisa dipalsukan', () => {
        const forged = dbMod.namespaceDbName({ company: 'x:1', userId: 2 });
        const genuine = dbMod.namespaceDbName({ company: 'x', userId: 1 });

        assert.notEqual(forged, genuine);
        assert.ok(forged.startsWith(dbMod.OFFLINE_DB_BASE_NAME + ':'));
    });

    it('record milik user lain adalah foreign; record milik user aktif tidak', () => {
        assert.equal(replayMod.isForeignOwner({ ownerUserId: 2 }, 1), true);
        assert.equal(replayMod.isForeignOwner({ ownerUserId: 1 }, 1), false);
    });

    it('record tanpa pemilik (null) dianggap foreign bila ada user aktif', () => {
        assert.equal(replayMod.isForeignOwner({ ownerUserId: null }, 1), true);
    });

    it('tanpa user aktif tidak ada yang ditolak (belum login = belum ada namespace)', () => {
        assert.equal(replayMod.isForeignOwner({ ownerUserId: 2 }, null), false);
    });
});

describe('recovery record syncing yatim (tab ditutup di tengah kirim)', () => {
    it('staleSyncingIds hanya memilih record berstatus syncing', () => {
        const records = [
            { clientMutationId: 'a', status: 'syncing' },
            { clientMutationId: 'b', status: 'pending' },
            { clientMutationId: 'c', status: 'syncing' },
            { clientMutationId: 'd', status: 'conflict' },
        ];

        assert.deepEqual(replayMod.staleSyncingIds(records), ['a', 'c']);
    });

    it('record yang dipulihkan langsung jatuh tempo (pending + nextAttemptAt = now)', () => {
        const now = 5000;
        const recovered = { status: 'pending', nextAttemptAt: now };

        assert.equal(queueMod.isDue(recovered, now), true);
    });
});

