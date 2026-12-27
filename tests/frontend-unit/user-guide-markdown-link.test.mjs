import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'user-guide-markdown-link-'));
const entryOut = join(outDir, 'user-guide-markdown-link.mjs');

let resolveHref;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            link: 'resources/js/lib/user-guide-markdown-link.ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    const mod = await import(pathToFileURL(entryOut).href);
    resolveHref = mod.resolveUserGuideMarkdownHref;
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('resolveUserGuideMarkdownHref', () => {
    it('maps relative guide .md links with anchors to SPA URLs', () => {
        assert.deepEqual(
            resolveHref('user-guide-accounts-receivable.md#penerimaan-piutang'),
            {
                to: '/user-guide?slug=accounts-receivable#penerimaan-piutang',
                isSpaLink: true,
                external: false,
            },
        );
    });

    it('maps ./-prefixed and extension-only guide links without hash', () => {
        assert.deepEqual(resolveHref('./user-guide-my-approvals.md'), {
            to: '/user-guide?slug=my-approvals',
            isSpaLink: true,
            external: false,
        });
        assert.deepEqual(resolveHref('user-guide-financial-reports.md'), {
            to: '/user-guide?slug=financial-reports',
            isSpaLink: true,
            external: false,
        });
    });

    it('treats http(s) and protocol-relative URLs as external, not internal SPA routes', () => {
        assert.deepEqual(resolveHref('https://lucide.dev/icons/'), {
            to: 'https://lucide.dev/icons/',
            isSpaLink: false,
            external: true,
        });
        assert.deepEqual(resolveHref('//example.com/path'), {
            to: '//example.com/path',
            isSpaLink: false,
            external: true,
        });
    });

    it('keeps hash-only links native and internal absolute paths in SPA router', () => {
        assert.deepEqual(resolveHref('#gambaran-umum'), {
            to: '#gambaran-umum',
            isSpaLink: false,
            external: false,
        });
        assert.deepEqual(resolveHref('/reports/ar-aging'), {
            to: '/reports/ar-aging',
            isSpaLink: true,
            external: false,
        });
        assert.deepEqual(resolveHref(undefined), {
            to: '',
            isSpaLink: false,
            external: false,
        });
    });

    it('covers every relative .md link in docs/user-guide-*.md as an SPA guide link', () => {
        const docsDir = join(root, 'docs');
        const files = readdirSync(docsDir).filter(
            (name) => name.startsWith('user-guide-') && name.endsWith('.md'),
        );
        let relativeMdCount = 0;

        for (const name of files) {
            const content = readFileSync(join(docsDir, name), 'utf8');
            const matches = content.matchAll(
                /\[[^\]]*\]\(\s*([^)#\s]+(?:#[^)\s]+)?)\s*\)/g,
            );
            for (const m of matches) {
                const href = m[1];
                if (/^(?:\.\/)?user-guide-[a-z0-9-]+\.md/.test(href)) {
                    relativeMdCount += 1;
                    const resolved = resolveHref(href);
                    assert.equal(
                        resolved.isSpaLink,
                        true,
                        `${name} -> ${href} must resolve as SPA link`,
                    );
                    assert.match(
                        resolved.to,
                        /^\/user-guide\?slug=[a-z0-9-]+(#[a-z0-9-]+)?$/,
                    );
                    assert.equal(resolved.external, false);
                }
            }
        }

        assert.ok(
            relativeMdCount >= 40,
            `expected the guide cross-links to be covered, found ${relativeMdCount}`,
        );
    });
});
