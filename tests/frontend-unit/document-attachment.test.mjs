// Lampiran jurnal dan faktur di dialog rincian (#2075): apa yang tampil menurut izin dan isi lampiran.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'document-attachment-'));

const STUBS = {
    '@/contexts/i18n-context': `
        const translation = { t: (key) => key, locale: 'id' };
        export const useTranslation = () => translation;
        export const useOptionalTranslation = () => translation;`,
    '@/hooks/usePermissions': `
        export const usePermissions = () => ({
            can: (name) => globalThis.__permissions.includes(name),
        });`,
    '@/lib/axios': `export default {};`,
    '@/lib/camera': `export const takePhoto = async () => null;`,
};

const stubPlugin = {
    name: 'stub',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: /^@\// }, (args) =>
            args.path in STUBS
                ? { path: args.path, namespace: 'stub' }
                : undefined,
        );
        pluginBuild.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
            contents: STUBS[args.path],
            loader: 'js',
            resolveDir: root,
        }));
    },
};

let ui;

before(async () => {
    const outfile = join(outDir, 'document-attachment.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { DocumentAttachmentSection } from '@/components/common/DocumentAttachmentSection';`,
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        outfile,
        logLevel: 'silent',
        plugins: [stubPlugin],
    });
    ui = createRequire(import.meta.url)(outfile);
});

after(() => rmSync(outDir, { recursive: true, force: true }));

const EMPTY = { has_attachment: false, attachment_original_name: null };
const FILLED = { has_attachment: true, attachment_original_name: 'memo.pdf' };

const render = (resource, record, permissions) => {
    globalThis.__permissions = permissions;

    return ui.renderToStaticMarkup(
        ui.createElement(
            ui.QueryClientProvider,
            { client: new ui.QueryClient() },
            ui.createElement(ui.DocumentAttachmentSection, {
                resource,
                ulid: '01JTESTULID',
                record,
            }),
        ),
    );
};

const shown = (html) => ({
    name: html.includes('memo.pdf'),
    download: html.includes('document-attachment-download'),
    remove: html.includes('document-attachment-remove'),
    choose: html.includes('type="file"'),
    save: html.includes('document-attachment-save'),
});

describe('lampiran dokumen', () => {
    for (const [resource, permission] of [
        ['journal-entries', 'journal_entry.edit'],
        ['customer-invoices', 'customer_invoice.edit'],
    ]) {
        it(`${resource}: pemegang izin ubah bisa memasang, mengganti, dan menghapus`, () => {
            const empty = render(resource, EMPTY, [permission]);
            assert.deepEqual(shown(empty), {
                name: false,
                download: false,
                remove: false,
                choose: true,
                save: false,
            });
            assert.match(empty, /document_attachment\.ui\.empty/);

            const filled = render(resource, FILLED, [permission]);
            assert.deepEqual(shown(filled), {
                name: true,
                download: true,
                remove: true,
                choose: true,
                save: false,
            });
            assert.match(filled, /document_attachment\.ui\.choose_replacement/);
        });

        it(`${resource}: tanpa izin ubah hanya bisa mengunduh`, () => {
            assert.deepEqual(shown(render(resource, FILLED, [])), {
                name: true,
                download: true,
                remove: false,
                choose: false,
                save: false,
            });
        });
    }

    it('batas berkas di layar sama dengan config/uploads.php', () => {
        const source = readFileSync(
            join(
                root,
                'resources/js/components/common/DocumentAttachmentSection.tsx',
            ),
            'utf8',
        );
        const config = readFileSync(join(root, 'config/uploads.php'), 'utf8');

        for (const purpose of [
            'journal_entry_attachment',
            'customer_invoice_attachment',
        ]) {
            const block = config
                .split(`'${purpose}' => [`)[1]
                .split('\n        ],')[0];
            const extensions = [
                ...block
                    .match(/'extensions' => \[([^\]]+)\]/)[1]
                    .matchAll(/'(\w+)'/g),
            ].map((match) => `.${match[1]}`);

            assert.ok(source.includes(`purpose: '${purpose}'`));
            assert.ok(source.includes(`ACCEPT = '${extensions.join(',')}'`));
            assert.match(block, /'max_kb' => 10240,/);
        }
        assert.match(source, /MAX_MB = 10;/);
    });
});
