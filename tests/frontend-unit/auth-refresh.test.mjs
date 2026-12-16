// Unit test klasifikasi & retry refresh auth (#1515).
//
// Bug: 429 dari /api/me membuat refreshAuth menghapus token dan logout.
// Helper murni di resources/js/lib/auth-refresh.ts diuji dengan node:test +
// esbuild (pola sama dengan test frontend-unit lain).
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
const outDir = mkdtempSync(join(tmpdir(), 'auth-refresh-'));

let authRefresh;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'auth-refresh': 'resources/js/lib/auth-refresh.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    authRefresh = await import(
        pathToFileURL(join(outDir, 'auth-refresh.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const httpError = (status, headers) => ({
    response: { status, headers },
});

describe('auth refresh error classification', () => {
    it('hanya 401 yang boleh menghapus sesi/token', () => {
        assert.equal(authRefresh.shouldClearAuthSession(httpError(401)), true);
        assert.equal(authRefresh.shouldClearAuthSession(httpError(429)), false);
        assert.equal(authRefresh.shouldClearAuthSession(httpError(500)), false);
        assert.equal(authRefresh.shouldClearAuthSession(httpError(503)), false);
        assert.equal(authRefresh.shouldClearAuthSession(httpError(403)), false);
        assert.equal(
            authRefresh.shouldClearAuthSession(new Error('network')),
            false,
        );
        assert.equal(authRefresh.shouldClearAuthSession(null), false);
    });

    it('menganggap 429, 5xx, dan network error sebagai retryable', () => {
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(429)), true);
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(500)), true);
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(502)), true);
        assert.equal(
            authRefresh.isAuthRefreshRetryable(new Error('offline')),
            true,
        );
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(401)), false);
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(403)), false);
        assert.equal(authRefresh.isAuthRefreshRetryable(httpError(422)), false);
    });
});

describe('Retry-After & backoff', () => {
    it('membaca Retry-After detik dan HTTP-date', () => {
        assert.equal(authRefresh.parseRetryAfterMs('7'), 7000);
        assert.equal(authRefresh.parseRetryAfterMs(5), 5000);
        assert.equal(authRefresh.parseRetryAfterMs('0'), null);
        assert.equal(authRefresh.parseRetryAfterMs('-3'), null);
        assert.equal(authRefresh.parseRetryAfterMs('bukan angka'), null);
        assert.equal(authRefresh.parseRetryAfterMs('', 1000), null);

        const now = Date.UTC(2026, 0, 1, 0, 0, 0);
        const future = new Date(now + 4000).toUTCString();
        assert.equal(authRefresh.parseRetryAfterMs(future, now), 4000);
        assert.equal(
            authRefresh.parseRetryAfterMs(
                new Date(now - 1000).toUTCString(),
                now,
            ),
            null,
        );
    });

    it('membaca header dari AxiosHeaders maupun objek biasa', () => {
        const axiosLike = {
            response: {
                status: 429,
                headers: {
                    get: (name) =>
                        name.toLowerCase() === 'retry-after' ? '3' : null,
                },
            },
        };
        assert.equal(authRefresh.getRetryAfterMs(axiosLike), 3000);

        const plain = httpError(429, { 'Retry-After': '4' });
        assert.equal(authRefresh.getRetryAfterMs(plain), 4000);

        const lower = httpError(429, { 'retry-after': '2' });
        assert.equal(authRefresh.getRetryAfterMs(lower), 2000);
    });

    it('menghitung backoff eksponensial, menghormati Retry-After, dan membatasi delay', () => {
        assert.equal(authRefresh.computeAuthRetryDelayMs(1), 1000);
        assert.equal(authRefresh.computeAuthRetryDelayMs(2), 2000);
        assert.equal(authRefresh.computeAuthRetryDelayMs(3), 4000);
        assert.equal(authRefresh.computeAuthRetryDelayMs(1, 7000), 7000);
        assert.equal(authRefresh.computeAuthRetryDelayMs(3, 1000), 4000);
        assert.equal(
            authRefresh.computeAuthRetryDelayMs(1, 120_000),
            authRefresh.AUTH_REFRESH_MAX_DELAY_MS,
        );
        assert.equal(
            authRefresh.computeAuthRetryDelayMs(10, null, {
                baseDelayMs: 1000,
                maxDelayMs: 5000,
            }),
            5000,
        );
    });
});

describe('fetchWithAuthRetry', () => {
    it('me-retry 429 maksimal 3 percobaan lalu failed tanpa unauthorized', async () => {
        let calls = 0;
        const sleeps = [];
        const retries = [];

        const outcome = await authRefresh.fetchWithAuthRetry(
            async () => {
                calls += 1;
                throw httpError(429, { 'Retry-After': '5' });
            },
            {
                sleep: async (ms) => {
                    sleeps.push(ms);
                },
                onRetry: (info) => retries.push(info),
            },
        );

        assert.equal(outcome.status, 'failed');
        assert.equal(outcome.attempts, 3);
        assert.equal(calls, 3);
        // Retry-After 5 dtk dihormati, lalu backoff eksponensial 2 dtk.
        assert.deepEqual(sleeps, [5000, 5000]);
        assert.equal(retries.length, 2);
    });

    it('mempertahankan token saat 429 lalu sukses pada percobaan berikutnya', async () => {
        let calls = 0;
        const sleeps = [];

        const outcome = await authRefresh.fetchWithAuthRetry(
            async () => {
                calls += 1;
                if (calls < 3) {
                    throw httpError(429);
                }

                return { user: { id: 1 } };
            },
            {
                sleep: async (ms) => {
                    sleeps.push(ms);
                },
            },
        );

        assert.equal(outcome.status, 'success');
        assert.deepEqual(outcome.data, { user: { id: 1 } });
        assert.equal(outcome.attempts, 3);
        assert.deepEqual(sleeps, [1000, 2000]);
    });

    it('me-retry 5xx dan network error dengan batas delay', async () => {
        let calls = 0;
        const sleeps = [];

        const outcome = await authRefresh.fetchWithAuthRetry(
            async () => {
                calls += 1;
                if (calls === 1) {
                    throw httpError(503);
                }
                if (calls === 2) {
                    throw new Error('network down');
                }

                return 'ok';
            },
            {
                sleep: async (ms) => {
                    sleeps.push(ms);
                },
            },
        );

        assert.equal(outcome.status, 'success');
        assert.equal(outcome.data, 'ok');
        assert.deepEqual(sleeps, [1000, 2000]);
    });

    it('401 langsung unauthorized tanpa retry', async () => {
        let calls = 0;
        const sleeps = [];

        const outcome = await authRefresh.fetchWithAuthRetry(
            async () => {
                calls += 1;
                throw httpError(401);
            },
            {
                sleep: async (ms) => {
                    sleeps.push(ms);
                },
            },
        );

        assert.equal(outcome.status, 'unauthorized');
        assert.equal(outcome.attempts, 1);
        assert.equal(calls, 1);
        assert.deepEqual(sleeps, []);
    });

    it('error non-retryable non-401 (mis. 403) tidak logout dan tidak retry', async () => {
        let calls = 0;

        const outcome = await authRefresh.fetchWithAuthRetry(async () => {
            calls += 1;
            throw httpError(403);
        });

        assert.equal(outcome.status, 'failed');
        assert.equal(calls, 1);
    });

    it('berhenti me-retry saat refresh digantikan (shouldStop)', async () => {
        let calls = 0;
        let stopped = false;
        const sleeps = [];

        const outcome = await authRefresh.fetchWithAuthRetry(
            async () => {
                calls += 1;
                throw httpError(429);
            },
            {
                sleep: async (ms) => {
                    sleeps.push(ms);
                    stopped = true;
                },
                shouldStop: () => stopped,
            },
        );

        assert.equal(outcome.status, 'failed');
        assert.equal(outcome.attempts, 1);
        assert.equal(calls, 1);
        assert.deepEqual(sleeps, [1000]);
    });
});
