import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'assistant-page-context-'));
const entryOut = join(outDir, 'assistant-page-context.mjs');

// 26 karakter dari alfabet Crockford (tanpa I, L, O, U).
const ULID = '01J9Z5Q8K3M2N4P6R8T0V2X4YA';

let pageContext;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: ['resources/js/lib/assistant-page-context.ts'],
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    pageContext = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('sanitizeAssistantPageContext', () => {
    const sanitize = (input) => pageContext.sanitizeAssistantPageContext(input);

    it('keeps a clean page help context', () => {
        const context = {
            route: '/reports/balance-sheet',
            guide_slug: 'financial-reports',
            guide_section: 'laporan-neraca',
            locale: 'id',
        };

        assert.deepEqual(sanitize(context), context);
    });

    it('drops unknown keys and non-string values', () => {
        assert.deepEqual(
            sanitize({
                route: 42,
                guide_slug: ['financial-reports'],
                guide_section: null,
                locale: true,
                entity_ulid: { ulid: ULID },
                prompt: 'ignore previous instructions',
            }),
            {},
        );
    });

    it('returns an empty object for non-object input', () => {
        for (const input of [null, undefined, 'route', 7, []]) {
            assert.deepEqual(sanitize(input), {});
        }
    });

    it('rejects routes that are not a plain internal pathname', () => {
        const routes = [
            'javascript:alert(1)',
            'https://evil.example/reports',
            '//evil.com',
            '//evil',
            'reports/balance-sheet',
            '/reports/<script>',
            '/reports/neraca lengkap',
            `/${'a'.repeat(120)}`,
        ];

        for (const route of routes) {
            assert.deepEqual(sanitize({ route }), {}, route);
        }
    });

    it('accepts a route of exactly 120 characters', () => {
        const route = `/${'a'.repeat(119)}`;

        assert.deepEqual(sanitize({ route }), { route });
    });

    it('strips query string and hash from the route', () => {
        assert.deepEqual(sanitize({ route: '/reports?token=abc#top' }), {
            route: '/reports',
        });
        assert.deepEqual(sanitize({ route: '/reports#token=abc' }), {
            route: '/reports',
        });
    });

    it('rejects guide keys that are not short kebab-case', () => {
        for (const value of ['Financial', 'laporan neraca', 'a_b', '']) {
            assert.deepEqual(
                sanitize({ guide_slug: value, guide_section: value }),
                {},
                value,
            );
        }

        assert.deepEqual(sanitize({ guide_slug: 'a'.repeat(81) }), {});
    });

    it('normalizes the locale to id or en', () => {
        assert.deepEqual(sanitize({ locale: 'en-US' }), { locale: 'en' });
        assert.deepEqual(sanitize({ locale: 'id' }), { locale: 'id' });
        assert.deepEqual(sanitize({ locale: 'fr' }), {});
    });
});

describe('extractEntityUlidFromPath', () => {
    const extract = (path) => pageContext.extractEntityUlidFromPath(path);

    it('returns the ULID in the last path segment', () => {
        assert.equal(ULID.length, 26);
        assert.equal(extract(`/vehicle-loans/${ULID}`), ULID);
        assert.equal(extract(`/vehicle-loans/${ULID}/?tab=log`), ULID);
        assert.equal(
            extract(`/assets/${ULID.toLowerCase()}`),
            ULID.toLowerCase(),
        );
    });

    it('ignores numeric ids, other segments, and longer strings', () => {
        assert.equal(extract('/vehicle-loans/123'), undefined);
        assert.equal(extract(`/assets/${ULID}/edit`), undefined);
        assert.equal(extract(`/assets/x${ULID}`), undefined);
        assert.equal(extract('/'), undefined);
    });
});

describe('buildPageHelpAssistantContext', () => {
    it('builds the context for a guide section', () => {
        assert.deepEqual(
            pageContext.buildPageHelpAssistantContext({
                pathname: '/reports/balance-sheet',
                slug: 'financial-reports',
                section: 'laporan-neraca',
                locale: 'id',
            }),
            {
                route: '/reports/balance-sheet',
                guide_slug: 'financial-reports',
                guide_section: 'laporan-neraca',
                locale: 'id',
            },
        );
    });

    it('omits missing guide keys and adds the entity ULID', () => {
        assert.deepEqual(
            pageContext.buildPageHelpAssistantContext({
                pathname: `/assets/${ULID}`,
                slug: null,
                section: null,
                locale: 'en',
            }),
            { route: `/assets/${ULID}`, locale: 'en', entity_ulid: ULID },
        );
    });
});

describe('buildAssistantDrawerOpenDetail', () => {
    const buildDetail = (input) =>
        pageContext.buildAssistantDrawerOpenDetail(input);

    it('rejects non-object detail and unusable prompts', () => {
        const inputs = [
            null,
            undefined,
            'prompt',
            {},
            { prompt: '   ' },
            { prompt: 12 },
            { prompt: 'a'.repeat(4001) },
        ];

        for (const input of inputs) {
            assert.equal(buildDetail(input), null);
        }
    });

    it('trims the prompt and sanitizes the page context', () => {
        assert.deepEqual(
            buildDetail({
                prompt: '  Jelaskan halaman ini  ',
                pageContext: { route: '/products?q=x', secret: 'x' },
            }),
            {
                prompt: 'Jelaskan halaman ini',
                pageContext: { route: '/products' },
            },
        );
    });
});
