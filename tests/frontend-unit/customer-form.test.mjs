// Batas kredit pada form dan rincian pelanggan (#2055).
//
// Form asli dirender ke string, lalu disubmit lewat react-hook-form dan schema Zod-nya. Hanya kerangka dialog dan
// komponen kolom yang diganti, untuk menangkap form serta props tiap kolom.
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
const outDir = mkdtempSync(join(tmpdir(), 'customer-form-'));

const capture = `(props) => {
    globalThis.__captured.fields[props.name] = props;
    return null;
}`;

const STUBS = {
    '@/components/common/EntityForm': `
        import { createElement } from 'react';
        import { FormProvider } from 'react-hook-form';
        export default (props) => {
            globalThis.__captured.form = props.form;
            globalThis.__captured.submit = async () => {
                let errors = {};
                await props.form.handleSubmit(props.onSubmit, (e) => { errors = e; })();
                return Object.fromEntries(
                    Object.entries(errors).map(([name, error]) => [name, error.message]),
                );
            };
            return createElement(FormProvider, props.form, props.children);
        };`,
    '@/components/common/InputField': `export const InputField = ${capture};`,
    '@/components/common/NameField': `export default ${capture};`,
    '@/components/common/SelectField': `export default ${capture};`,
    '@/components/common/TextareaField': `export const TextareaField = ${capture};`,
    '@/components/common/DatePickerField': `export const DatePickerField = ${capture};`,
    '@/components/common/SwitchField': `export const SwitchField = ${capture};`,
    '@/components/common/PartyContactFields': `
        export const PartyEmailPhoneFields = () => null;
        export const PartyBranchCategoryFields = () => null;`,
    '@/components/custom-fields/EntityCustomFieldsSection': `
        export const EntityCustomFieldsSection = () => null;`,
    '@/components/common/ViewModalShell': `
        export const ViewModalShell = (props) => props.children;`,
    '@/components/common/ViewField': `
        export const ViewField = (props) => {
            globalThis.__captured.view[props.label] = props.value;
            return null;
        };`,
    '@/contexts/i18n-context': `
        const translation = { t: (key) => key, locale: 'id' };
        export const useTranslation = () => translation;
        export const useOptionalTranslation = () => translation;`,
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
    const outfile = join(outDir, 'customer-form.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { CustomerForm } from '@/components/customers/CustomerForm';
                export { CustomerViewModal } from '@/components/customers/CustomerViewModal';
                export { setRegionalNumberFormatSettings } from '@/utils/number-format';`,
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
    ui.setRegionalNumberFormatSettings({ currency: 'IDR' });
});

after(() => {
    delete globalThis.__captured;
    delete globalThis.__APP_REGIONAL_NUMBER_FORMAT_SETTINGS__;
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    globalThis.__captured = { fields: {}, view: {} };
});

const customer = {
    id: 7,
    ulid: '01JZ0000000000000000000007',
    name: 'PT Sinar Mandiri',
    email: 'keuangan@sinarmandiri.example.com',
    phone: null,
    address: 'Jl. Jenderal Sudirman No. 45',
    branch: { id: 1, name: 'Kantor Pusat' },
    category: { id: 2, name: 'Grosir' },
    category_id: 2,
    status: 'active',
    notes: null,
    credit_limit: '50000000.00',
};

const renderForm = (entity = customer) => {
    const saved = [];
    ui.renderToStaticMarkup(
        ui.createElement(ui.CustomerForm, {
            open: true,
            onOpenChange: () => {},
            entity,
            onSubmit: (data) => saved.push(data),
        }),
    );
    return { ...globalThis.__captured, saved };
};

const viewedCreditLimit = (credit_limit) => {
    ui.renderToStaticMarkup(
        ui.createElement(ui.CustomerViewModal, {
            open: true,
            onClose: () => {},
            item: { ...customer, credit_limit },
        }),
    );
    return globalThis.__captured.view['form_fields.customers.credit_limit'];
};

describe('batas kredit pada form pelanggan', () => {
    it('kosong untuk pelanggan baru dan berisi nilai tersimpan saat mengubah', () => {
        assert.equal(renderForm(null).form.getValues('credit_limit'), '');
        assert.equal(
            renderForm().form.getValues('credit_limit'),
            '50000000.00',
        );
    });

    it('memakai input teks supaya angka berpemisah ribuan tidak terbaca kosong', () => {
        const { credit_limit: field } = renderForm().fields;

        assert.equal(field.label.key, 'form_fields.customers.credit_limit');
        assert.equal(field.type, undefined);
        assert.equal(field.inputMode, 'decimal');
    });

    it('mengirim angka yang valid, termasuk kosong dan 0', async () => {
        for (const [typed, sent] of [
            ['50000000.00', '50000000.00'],
            [' 1500000.5 ', '1500000.5'],
            ['9999999999999.99', '9999999999999.99'],
            ['0', '0'],
            ['', ''],
        ]) {
            const { form, submit, saved } = renderForm();
            form.setValue('credit_limit', typed);

            assert.deepEqual(await submit(), {});
            assert.equal(saved[0].credit_limit, sent);
        }
    });

    it('menolak angka negatif, berpemisah ribuan, lebih dari dua desimal, dan terlalu besar', async () => {
        for (const typed of [
            '-1',
            '50.000.000',
            '50,000,000',
            '50.000',
            '1500000,50',
            '1e6',
            'lima juta',
            '10000000000000',
        ]) {
            const { form, submit, saved } = renderForm();
            form.setValue('credit_limit', typed);

            assert.deepEqual(
                await submit(),
                { credit_limit: 'validation.customer.credit_limit_invalid' },
                typed,
            );
            assert.equal(saved.length, 0);
        }
    });
});

describe('batas kredit pada rincian pelanggan', () => {
    it('memakai mata uang dan pemisah dari Setting', () => {
        assert.match(viewedCreditLimit('50000000.00'), /^Rp\s50\.000\.000$/);
    });

    it('menampilkan 0 sebagai tanpa batas', () => {
        assert.equal(
            viewedCreditLimit('0.00'),
            'form_fields.customers.credit_limit_unlimited',
        );
    });
});
