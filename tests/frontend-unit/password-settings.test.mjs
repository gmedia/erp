// Halaman Pengaturan > Kata sandi (#2080): kapan kata sandi saat ini diminta, dan ke mana dikirim.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, beforeEach, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'password-settings-'));

const passthrough = 'export default ({ children }) => children;';

const STUBS = {
    // SettingsSection menangkap elemen <form> supaya onSubmit bisa dipanggil tanpa DOM.
    '@/components/common/settings': `
        export const SettingsRow = ({ children }) => children;
        export const SettingsSaveButton = () => null;
        export const SettingsSection = ({ children }) => {
            globalThis.__page.form = children;
            return children;
        };`,
    '@/contexts/auth-context': `
        export const useAuth = () => ({
            user: globalThis.__page.user,
            refreshAuth: async () => { globalThis.__page.calls.push(['refresh']); },
        });`,
    '@/contexts/i18n-context': `
        export const useTranslation = () => ({ t: (key) => key });`,
    '@/layouts/app-layout': passthrough,
    '@/layouts/settings/layout': passthrough,
    '@/lib/axios': `
        export default {
            put: async (url, data) => {
                globalThis.__page.calls.push(['put', url, data]);
                if (globalThis.__page.failure) throw globalThis.__page.failure;
            },
        };`,
    '@/utils/i18nFallback': `
        export const useToastTranslator = () => (key) => key;
        export const translateOr = (t, key, fallback) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };`,
    'react-helmet-async': 'export const Helmet = () => null;',
    sonner: 'export const toast = { success: () => {}, error: () => {} };',
};

const stubPlugin = {
    name: 'stub',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: /.*/ }, (args) =>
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
const originalFormData = globalThis.FormData;

before(async () => {
    const outfile = join(outDir, 'password-settings.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { default as Password } from '@/pages/settings/password';`,
            resolveDir: root,
            loader: 'js',
        },
        outfile,
        bundle: true,
        format: 'cjs',
        platform: 'node',
        target: 'node20',
        jsx: 'automatic',
        tsconfig: join(root, 'tsconfig.json'),
        plugins: [stubPlugin],
        define: { 'import.meta.env': '{}' },
        logLevel: 'silent',
    });
    ui = createRequire(import.meta.url)(outfile);

    globalThis.document = { getElementById: () => null };
    globalThis.FormData = class {
        constructor(form) {
            this.form = form;
        }

        entries() {
            return Object.entries(this.form);
        }
    };
});

after(() => {
    globalThis.FormData = originalFormData;
    delete globalThis.document;
    delete globalThis.__page;
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    globalThis.__page = { user: null, calls: [], failure: null, form: null };
});

const render = (user) => {
    globalThis.__page.user = user;

    return ui.renderToStaticMarkup(ui.createElement(ui.Password));
};

const submit = (fields) =>
    globalThis.__page.form.props.onSubmit({
        preventDefault: () => {},
        currentTarget: fields,
    });

describe('kolom kata sandi saat ini', () => {
    it('hanya disembunyikan bila akun pasti belum punya kata sandi', () => {
        for (const [user, visible] of [
            [{ has_password: true }, true],
            [{ has_password: false }, false],
            // Respons login belum membawa has_password; /api/me menyusul.
            [{}, true],
            [null, true],
        ]) {
            const html = render(user);

            assert.equal(html.includes('name="current_password"'), visible);
            assert.ok(html.includes('name="password"'));
            assert.ok(html.includes('name="password_confirmation"'));
        }
    });
});

describe('simpan', () => {
    const fields = {
        current_password: 'lama',
        password: 'kata-sandi-baru',
        password_confirmation: 'kata-sandi-baru',
    };

    it('mengirim ke /api/password lalu memuat ulang data pengguna', async () => {
        render({ has_password: true });
        await submit(fields);

        assert.deepEqual(globalThis.__page.calls, [
            ['put', '/api/password', fields],
            ['refresh'],
        ]);
    });

    it('tidak memuat ulang data pengguna bila ditolak server', async () => {
        render({ has_password: true });
        globalThis.__page.failure = Object.assign(new Error('422'), {
            isAxiosError: true,
            response: {
                status: 422,
                data: { errors: { current_password: ['Salah.'] } },
            },
        });
        await submit(fields);

        assert.deepEqual(globalThis.__page.calls, [
            ['put', '/api/password', fields],
        ]);
    });
});
