// Kirim dokumen lewat email (#2050): aturan isian dan izin tombol.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'document-email-'));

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
    const outfile = join(outDir, 'document-email.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { SendDocumentEmail } from '@/components/common/SendDocumentEmail';
                export { documentEmailSchema, splitEmails } from '@/utils/document-email';`,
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

const values = (overrides) => ({
    to: 'pembeli@example.com',
    cc: '',
    subject: '',
    message: '',
    ...overrides,
});

const issues = (overrides) => {
    const result = ui.documentEmailSchema.safeParse(values(overrides));

    return result.success
        ? []
        : result.error.issues.map((issue) => [issue.path[0], issue.message]);
};

describe('isian email dokumen', () => {
    it('hanya penerima yang wajib', () => {
        assert.deepEqual(issues({}), []);
        assert.deepEqual(issues({ to: '  pembeli@example.com ' }), []);
        for (const to of ['', 'bukan-email', 'a@example.com, b@example.com']) {
            assert.deepEqual(issues({ to }), [
                ['to', 'document_email.ui.to_invalid'],
            ]);
        }
    });

    it('memecah cc dan menolak alamat salah atau lebih dari lima', () => {
        assert.deepEqual(
            ui.splitEmails(' a@example.com, b@example.com;c@example.com\n'),
            ['a@example.com', 'b@example.com', 'c@example.com'],
        );
        assert.deepEqual(ui.splitEmails(' , '), []);
        assert.deepEqual(issues({ cc: 'a@example.com, b@example.com' }), []);

        const six = Array.from({ length: 6 }, (_, i) => `cc${i}@example.com`);
        for (const cc of ['a@example.com, salah', six.join(', ')]) {
            assert.deepEqual(issues({ cc }), [
                ['cc', 'document_email.ui.cc_invalid'],
            ]);
        }
    });

    it('membatasi panjang subjek dan pesan seperti backend', () => {
        assert.deepEqual(
            issues({ subject: 'a'.repeat(151), message: 'a'.repeat(5001) }),
            [
                ['subject', 'document_email.ui.subject_too_long'],
                ['message', 'document_email.ui.message_too_long'],
            ],
        );
    });
});

describe('tombol Kirim Email', () => {
    const render = (resource, permissions) => {
        globalThis.__permissions = permissions;

        return ui.renderToStaticMarkup(
            ui.createElement(
                ui.QueryClientProvider,
                { client: new ui.QueryClient() },
                ui.createElement(ui.SendDocumentEmail, {
                    resource,
                    ulid: '01JTESTULID',
                }),
            ),
        );
    };

    it('tampil hanya untuk pemegang izin edit modulnya', () => {
        for (const [resource, permission] of [
            ['sales-quotations', 'sales_quotation'],
            ['customer-invoices', 'customer_invoice'],
            ['purchase-orders', 'purchase_order'],
        ]) {
            assert.equal(render(resource, [permission]), '');
            assert.match(
                render(resource, [permission, `${permission}.edit`]),
                /document_email\.ui\.send/,
            );
        }
    });
});
