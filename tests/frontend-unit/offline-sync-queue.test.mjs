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

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            ulid: 'resources/js/lib/offline/ulid.ts',
            queue: 'resources/js/lib/offline/queue.ts',
            replay: 'resources/js/lib/offline/replay.ts',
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

describe('classifyResult', () => {
    it('409 idempotency.in_progress -> retry (pemilik lain masih mengirim)', () => {
        assert.equal(
            replayMod.classifyResult({
                status: 409,
                errorCode: 'idempotency.in_progress',
            }),
            'retry',
        );
    });

    it('409 stale_record.conflict -> conflict', () => {
        assert.equal(
            replayMod.classifyResult({
                status: 409,
                errorCode: 'stale_record.conflict',
            }),
            'conflict',
        );
    });

    it('401 -> auth (bukan failed permanen)', () => {
        assert.equal(replayMod.classifyResult({ status: 401, errorCode: null }), 'auth');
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

describe('recovery record syncing yatim (tab ditutup di tengah kirim)', () => {
    it('staleSyncingIds hanya memilih record syncing yang basi', () => {
        const now = 1_000_000;
        const records = [
            { clientMutationId: 'a', status: 'syncing', syncingAt: now - 200_000 },
            { clientMutationId: 'b', status: 'pending', syncingAt: null },
            { clientMutationId: 'c', status: 'syncing', syncingAt: now - 1_000 },
            { clientMutationId: 'd', status: 'conflict', syncingAt: now - 200_000 },
            { clientMutationId: 'e', status: 'syncing', syncingAt: null },
        ];

        assert.deepEqual(replayMod.staleSyncingIds(records, now), ['a', 'e']);
    });

    it('record yang dipulihkan langsung jatuh tempo (pending + nextAttemptAt = now)', () => {
        const now = 5000;
        const recovered = { status: 'pending', nextAttemptAt: now };

        assert.equal(queueMod.isDue(recovered, now), true);
    });
});

