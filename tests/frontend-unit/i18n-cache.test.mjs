// Unit test cache katalog i18n sisi klien (#1803).
//
// Cache dibatasi 2 locale, berversi, aman terhadap QuotaExceededError/
// SecurityError, dan memvalidasi JSON localStorage secara defensif.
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
const outDir = mkdtempSync(join(tmpdir(), 'i18n-cache-'));

let i18nCache;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'i18n-cache': 'resources/js/lib/i18n-cache.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    i18nCache = await import(
        pathToFileURL(join(outDir, 'i18n-cache.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    // Clear memory only; individual tests own their storage adapter.
    i18nCache.clearCachedTranslations(null);
});

function createMemoryStorage(initial = {}) {
    const data = new Map(Object.entries(initial));

    return {
        get length() {
            return data.size;
        },
        key(index) {
            return [...data.keys()][index] ?? null;
        },
        getItem(key) {
            return data.has(key) ? data.get(key) : null;
        },
        setItem(key, value) {
            data.set(key, String(value));
        },
        removeItem(key) {
            data.delete(key);
        },
        keys() {
            return [...data.keys()];
        },
    };
}

function createThrowingStorage() {
    return {
        get length() {
            throw new Error('SecurityError');
        },
        key() {
            throw new Error('SecurityError');
        },
        getItem() {
            throw new Error('SecurityError');
        },
        setItem() {
            const error = new Error('QuotaExceededError');
            error.name = 'QuotaExceededError';
            throw error;
        },
        removeItem() {
            throw new Error('SecurityError');
        },
    };
}

describe('cache katalog i18n', () => {
    it('mengembalikan katalog dari memori lalu dari localStorage setelah memori dibersihkan', () => {
        const storage = createMemoryStorage();
        const translations = { auth: { login: 'Masuk' } };

        i18nCache.setCachedTranslations('id', 'v1', translations, storage);

        assert.deepEqual(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            translations,
        );
        // Memory hit even when the supplied storage is empty.
        assert.deepEqual(
            i18nCache.getCachedTranslations('id', 'v1', createMemoryStorage()),
            translations,
        );

        // Simulate a reload: drop memory while localStorage remains intact.
        i18nCache.clearCachedTranslations(null);

        assert.deepEqual(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            translations,
        );
    });

    it('cache miss saat versi berubah dan kunci versi lama dihapus untuk locale itu', () => {
        const storage = createMemoryStorage();

        i18nCache.setCachedTranslations('en', 'v1', { label: 'v1' }, storage);
        const oldKeys = storage.keys();
        assert.equal(oldKeys.length, 1);
        assert.ok(
            oldKeys[0].startsWith(i18nCache.I18N_CACHE_PREFIX),
        );

        i18nCache.setCachedTranslations('en', 'v2', { label: 'v2' }, storage);

        assert.equal(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            null,
        );
        assert.deepEqual(
            i18nCache.getCachedTranslations('en', 'v2', storage),
            { label: 'v2' },
        );
        assert.equal(storage.keys().length, 1);
        assert.notDeepEqual(storage.keys(), oldKeys);
        assert.ok(storage.keys()[0].includes('v2'));
    });

    it('membatasi cache ke dua locale dan mengeluarkan locale tertua dari memori dan localStorage', () => {
        const storage = createMemoryStorage();

        i18nCache.setCachedTranslations(
            'en',
            'v1',
            { label: 'English' },
            storage,
        );
        i18nCache.setCachedTranslations(
            'id',
            'v1',
            { label: 'Indonesia' },
            storage,
        );
        i18nCache.setCachedTranslations(
            'fr',
            'v1',
            { label: 'Français' },
            storage,
        );

        assert.equal(storage.keys().length, i18nCache.MAX_CACHED_LOCALES);
        assert.equal(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            null,
        );
        assert.equal(i18nCache.getCachedTranslations('en', 'v1', null), null);
        assert.deepEqual(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            { label: 'Indonesia' },
        );
        assert.deepEqual(
            i18nCache.getCachedTranslations('fr', 'v1', storage),
            { label: 'Français' },
        );
        assert.deepEqual(i18nCache.getCachedTranslations('id', 'v1', null), {
            label: 'Indonesia',
        });
    });

    it('mempertahankan locale yang baru diakses saat eviction (LRU)', () => {
        const storage = createMemoryStorage();

        i18nCache.setCachedTranslations('en', 'v1', { label: 'en' }, storage);
        i18nCache.setCachedTranslations('id', 'v1', { label: 'id' }, storage);
        assert.deepEqual(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            { label: 'en' },
        );

        i18nCache.setCachedTranslations('fr', 'v1', { label: 'fr' }, storage);

        assert.equal(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            null,
        );
        assert.deepEqual(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            { label: 'en' },
        );
    });

    it('tetap berfungsi lewat memori saat storage melempar QuotaExceededError/SecurityError', () => {
        const storage = createThrowingStorage();
        const translations = { auth: { login: 'Masuk' } };

        assert.doesNotThrow(() =>
            i18nCache.setCachedTranslations('id', 'v1', translations, storage),
        );
        assert.deepEqual(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            translations,
        );

        assert.doesNotThrow(() =>
            i18nCache.clearCachedTranslations(storage),
        );
        assert.equal(
            i18nCache.getCachedTranslations('id', 'v1', storage),
            null,
        );
    });

    it('tetap bekerja tanpa localStorage (SSR/Node) melalui memori', () => {
        i18nCache.setCachedTranslations('en', 'v1', { label: 'English' });

        assert.deepEqual(i18nCache.getCachedTranslations('en', 'v1'), {
            label: 'English',
        });
    });

    it('mengabaikan JSON korup di localStorage, mengembalikan null, dan membersihkan kunci', () => {
        const storage = createMemoryStorage();

        i18nCache.setCachedTranslations(
            'en',
            'v1',
            { auth: { login: 'Log in' } },
            storage,
        );
        const [key] = storage.keys();
        assert.ok(key);

        storage.setItem(key, '{not valid json');
        i18nCache.clearCachedTranslations(null);

        assert.equal(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            null,
        );
        assert.equal(storage.getItem(key), null);
        assert.equal(storage.keys().length, 0);
    });

    it('menolak entri localStorage dengan bentuk atau versi tidak valid', () => {
        const storage = createMemoryStorage();
        const key = `${i18nCache.I18N_CACHE_PREFIX}en:v1`;
        const invalidEntries = [
            'null',
            '[]',
            JSON.stringify({ version: 'v1', translations: [] }),
            JSON.stringify({ version: 123, translations: {} }),
            JSON.stringify({ version: 'other', translations: {} }),
            JSON.stringify({ version: 'v1', translations: null }),
        ];

        for (const raw of invalidEntries) {
            storage.setItem(key, raw);
            i18nCache.clearCachedTranslations(null);

            assert.equal(
                i18nCache.getCachedTranslations('en', 'v1', storage),
                null,
            );
            assert.equal(storage.getItem(key), null);
        }
    });

    it('membersihkan entri korup locale lain saat menyimpan locale baru', () => {
        const storage = createMemoryStorage();
        const corruptKey = `${i18nCache.I18N_CACHE_PREFIX}de:v1`;
        storage.setItem(
            corruptKey,
            JSON.stringify({ version: 'v2', translations: {} }),
        );

        i18nCache.setCachedTranslations('en', 'v1', { label: 'en' }, storage);

        assert.equal(storage.getItem(corruptKey), null);
        assert.deepEqual(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            { label: 'en' },
        );
    });

    it('clearCachedTranslations menghapus entri cache tanpa menyentuh kunci lain', () => {
        const storage = createMemoryStorage({ unrelated: 'keep' });

        i18nCache.setCachedTranslations('en', 'v1', { label: 'en' }, storage);
        i18nCache.setCachedTranslations('id', 'v1', { label: 'id' }, storage);
        i18nCache.clearCachedTranslations(storage);

        assert.equal(
            i18nCache.getCachedTranslations('en', 'v1', storage),
            null,
        );
        assert.equal(i18nCache.getCachedTranslations('en', 'v1', null), null);
        assert.equal(storage.getItem('unrelated'), 'keep');
        assert.equal(
            storage
                .keys()
                .filter((key) =>
                    key.startsWith(i18nCache.I18N_CACHE_PREFIX),
                ).length,
            0,
        );
    });
});
