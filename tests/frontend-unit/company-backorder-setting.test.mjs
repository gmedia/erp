// Pengaturan backorder per perusahaan di form & dialog rincian perusahaan (#2281).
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
const outDir = mkdtempSync(join(tmpdir(), 'company-backorder-'));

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
    '@/components/common/AsyncSelectField': `export default ${capture};`,
    '@/components/common/ChunkedFileInput': `export const ChunkedFileInput = () => null;`,
    '@/components/common/DatePickerField': `export const DatePickerField = ${capture};`,
    '@/components/common/InputField': `export const InputField = ${capture};`,
    '@/components/common/SelectField': `export default ${capture};`,
    '@/components/common/SwitchField': `export const SwitchField = ${capture};`,
    '@/components/common/TextareaField': `export const TextareaField = ${capture};`,
    '@/components/common/ViewModalShell': `
        export const ViewModalShell = (props) => props.children;`,
    '@/components/common/ViewField': `
        export const ViewField = (props) => {
            globalThis.__captured.view[props.label] = props.value;
            return null;
        };`,
    '@/components/tax/useTaxFormText': `export const useFormOpenCycleKey = () => 'cycle';`,
    '@/components/ui/alert': `
        export const Alert = ({ children }) => children;
        export const AlertDescription = ({ children }) => children;
        export const AlertTitle = ({ children }) => children;`,
    '@/components/ui/badge': `export const Badge = ({ children }) => children;`,
    '@/contexts/i18n-context': `
        const translation = { t: (key) => key, locale: 'en' };
        export const useTranslation = () => translation;
        export const useOptionalTranslation = () => translation;`,
    '@/hooks/usePermissions': `
        export const usePermissions = () => ({ can: () => true });`,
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
    const outfile = join(outDir, 'company-backorder.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { CompanyForm } from '@/components/companies/CompanyForm';
                export { CompanyViewDialog } from '@/components/companies/CompanyViewDialog';
                export {
                    getCompanyFormDefaults,
                    toCompanyPayload,
                    toSalesBackorderMode,
                    fromSalesBackorderMode,
                } from '@/components/companies/company-helpers';`,
            resolveDir: root,
            loader: 'js',
        },
        outfile,
        bundle: true,
        format: 'cjs',
        platform: 'node',
        target: 'node20',
        jsx: 'automatic',
        plugins: [stubPlugin],
    });
    ui = createRequire(import.meta.url)(outfile);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    globalThis.__captured = { fields: {}, view: {}, form: null, submit: null };
});

function baseCompany(overrides = {}) {
    return {
        id: 10,
        ulid: '01JAAAAAAAAAAAAAAAAAAAAAAA',
        code: 'CMP-01',
        name: 'PT Mitra Niaga',
        legal_name: null,
        tax_id: null,
        is_pkp: false,
        base_currency_id: null,
        parent_company_id: null,
        ownership_percentage: '100.00',
        consolidation_method: 'full',
        acquisition_date: null,
        acquisition_exchange_rate: null,
        logo_path: null,
        logo_url: null,
        address: null,
        phone: null,
        email: null,
        website: null,
        pdf_signer_name: null,
        pdf_signer_title: null,
        has_pdf_signature: false,
        is_default: false,
        is_active: true,
        portal_enabled: false,
        sales_backorder_enabled: null,
        created_at: null,
        updated_at: null,
        ...overrides,
    };
}

describe('Company backorder setting UI & helpers', () => {
    it('maps null/true/false between API boolean|null and form mode inherit/enabled/disabled', () => {
        assert.equal(ui.toSalesBackorderMode(null), 'inherit');
        assert.equal(ui.toSalesBackorderMode(undefined), 'inherit');
        assert.equal(ui.toSalesBackorderMode(true), 'enabled');
        assert.equal(ui.toSalesBackorderMode(false), 'disabled');

        assert.equal(ui.fromSalesBackorderMode('inherit'), null);
        assert.equal(ui.fromSalesBackorderMode('enabled'), true);
        assert.equal(ui.fromSalesBackorderMode('disabled'), false);

        const defaults = ui.getCompanyFormDefaults(
            baseCompany({ sales_backorder_enabled: false }),
        );
        assert.equal(defaults.sales_backorder_enabled, 'disabled');
        assert.equal(ui.toCompanyPayload(defaults).sales_backorder_enabled, false);
    });

    it('renders SelectField for sales_backorder_enabled with all three modes and submits cleanly', async () => {
        let submitted = null;
        ui.renderToStaticMarkup(
            ui.createElement(ui.CompanyForm, {
                open: true,
                onOpenChange: () => {},
                entity: baseCompany({ sales_backorder_enabled: null }),
                onSubmit: (data) => {
                    submitted = data;
                },
            }),
        );

        const select = globalThis.__captured.fields.sales_backorder_enabled;
        assert.ok(select, 'sales_backorder_enabled SelectField should render');
        assert.deepEqual(
            select.options.map((opt) => opt.value),
            ['inherit', 'enabled', 'disabled'],
        );

        globalThis.__captured.form.setValue('sales_backorder_enabled', 'enabled');
        const errors = await globalThis.__captured.submit();
        assert.deepEqual(errors, {});
        assert.equal(submitted?.sales_backorder_enabled, 'enabled');
        assert.equal(ui.toCompanyPayload(submitted).sales_backorder_enabled, true);
    });

    it('displays inherit/enabled/disabled label in CompanyViewDialog', () => {
        for (const [value, expectedKey] of [
            [null, 'sales_backorder.ui.mode_inherit'],
            [true, 'sales_backorder.ui.mode_enabled'],
            [false, 'sales_backorder.ui.mode_disabled'],
        ]) {
            globalThis.__captured.view = {};
            ui.renderToStaticMarkup(
                ui.createElement(ui.CompanyViewDialog, {
                    open: true,
                    onClose: () => {},
                    item: baseCompany({ sales_backorder_enabled: value }),
                }),
            );
            assert.equal(
                globalThis.__captured.view['form_fields.companies.sales_backorder_enabled'],
                expectedKey,
            );
        }
    });
});
