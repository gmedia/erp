// Kolom penyusutan pada form aset dan templat impornya (#2023).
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
const outDir = mkdtempSync(join(tmpdir(), 'asset-form-'));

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
    '@/components/common/SelectField': `export default ${capture};`,
    '@/components/common/InputField': `export const InputField = ${capture};`,
    '@/components/common/DatePickerField': `export const DatePickerField = ${capture};`,
    '@/components/common/StatusSelectField': `export const StatusSelectField = () => null;`,
    '@/components/common/TextareaField': `export const TextareaField = () => null;`,
    '@/components/common/ImportDialog': `
        export default (props) => {
            globalThis.__captured.importDialog = props;
            return null;
        };`,
    '@/components/common/EntityCrudPage': `
        export const createEntityCrudPage = (config) => () => config.toolbarActions;`,
    '@/utils/entity-configs/asset': `export const assetConfig = {};`,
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
    const outfile = join(outDir, 'asset-form.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { AssetForm } from '@/components/assets/AssetForm';
                export { default as AssetsPage } from '@/pages/assets/index';`,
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
});

after(() => {
    delete globalThis.__captured;
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    globalThis.__captured = { fields: {} };
});

const asset = {
    id: 7,
    ulid: '01JZ0000000000000000000007',
    asset_code: 'FA-2026-0007',
    name: 'Mesin Fotokopi Kantor',
    asset_category_id: 2,
    branch_id: 1,
    purchase_date: '2026-01-01T00:00:00+00:00',
    purchase_cost: '12000000.00',
    currency: 'IDR',
    warranty_end_date: null,
    status: 'active',
    condition: 'good',
    notes: null,
    depreciation_method: 'declining_balance',
    depreciation_start_date: '2026-01-01T00:00:00+00:00',
    useful_life_months: 48,
    salvage_value: '1000000.00',
    depreciation_expense_account_id: 53,
    accumulated_depr_account_id: 12,
    depreciation_expense_account: {
        id: 53,
        code: '53000',
        name: 'Beban Penyusutan',
    },
    accumulated_depr_account: null,
};

const DEPRECIATION_FIELDS = [
    'depreciation_method',
    'depreciation_start_date',
    'useful_life_months',
    'salvage_value',
    'depreciation_expense_account_id',
    'accumulated_depr_account_id',
];

const pick = (payload) =>
    Object.fromEntries(DEPRECIATION_FIELDS.map((key) => [key, payload[key]]));

const renderForm = (entity = asset) => {
    const saved = [];
    ui.renderToStaticMarkup(
        ui.createElement(ui.AssetForm, {
            open: true,
            onOpenChange: () => {},
            entity,
            onSubmit: (data) => saved.push(data),
        }),
    );
    return { ...globalThis.__captured, saved };
};

describe('kolom penyusutan pada form aset', () => {
    it('tampil saat menambah dan mengubah aset', () => {
        for (const entity of [null, asset]) {
            globalThis.__captured = { fields: {} };
            const { fields } = renderForm(entity);

            assert.deepEqual(
                DEPRECIATION_FIELDS.filter((name) => !fields[name]?.label),
                [],
            );
        }
    });

    it('mengirim nilai yang tersimpan tanpa perubahan', async () => {
        const { submit, saved } = renderForm();

        assert.deepEqual(await submit(), {});
        assert.deepEqual(pick(saved[0]), {
            depreciation_method: 'declining_balance',
            depreciation_start_date: '2026-01-01',
            useful_life_months: '48',
            salvage_value: '1000000.00',
            depreciation_expense_account_id: '53',
            accumulated_depr_account_id: '12',
        });
    });

    it('menampilkan akun tersimpan tanpa mencarinya di COA aktif', () => {
        const { fields } = renderForm();

        assert.equal(
            fields.depreciation_expense_account_id.initialLabel,
            '53000 Beban Penyusutan',
        );
        assert.equal(
            fields.accumulated_depr_account_id.initialLabel,
            undefined,
        );
    });

    it('menolak masa manfaat pecahan atau negatif dan nilai sisa negatif', async () => {
        const invalid = [
            ['useful_life_months', '12.5', 'useful_life_whole_number'],
            ['useful_life_months', '-1', 'useful_life_whole_number'],
            ['salvage_value', '-0.01', 'salvage_value_min_zero'],
        ];

        for (const [name, value, rule] of invalid) {
            const { form, submit, saved } = renderForm();
            form.setValue(name, value);

            assert.deepEqual(await submit(), {
                [name]: `validation.asset.${rule}`,
            });
            assert.equal(saved.length, 0);
        }
    });

    it('boleh dikosongkan', async () => {
        const { form, submit, saved } = renderForm();
        for (const name of DEPRECIATION_FIELDS.slice(1)) {
            form.setValue(name, '');
        }

        assert.deepEqual(await submit(), {});
        assert.deepEqual(pick(saved[0]), {
            depreciation_method: 'declining_balance',
            depreciation_start_date: null,
            useful_life_months: '',
            salvage_value: '',
            depreciation_expense_account_id: '',
            accumulated_depr_account_id: '',
        });
    });
});

describe('masa manfaat dari kategori', () => {
    const IT = { id: 1, name: 'Peralatan IT', useful_life_months_default: 36 };
    const VEHICLE = {
        id: 2,
        name: 'Kendaraan',
        useful_life_months_default: 96,
    };
    const LAND = { id: 3, name: 'Tanah', useful_life_months_default: null };

    /** Lewat jalur onChange yang dipakai kolom asli, supaya status form sama dengan saat pengguna mengetik. */
    const type = ({ form }, name, value) =>
        form.register(name).onChange({ target: { name, value } });

    /** Urutannya sama dengan AsyncSelect: nilai kolom dulu, lalu onItemSelect. */
    const pickCategory = async (view, category) => {
        await type(view, 'asset_category_id', String(category.id));
        view.fields.asset_category_id.onItemSelect?.(category);
    };

    const usefulLife = ({ form }) => form.getValues('useful_life_months');

    it('mengisi aset baru dan mengikuti pergantian kategori', async () => {
        const view = renderForm(null);

        await pickCategory(view, IT);
        assert.equal(usefulLife(view), '36');

        await pickCategory(view, VEHICLE);
        assert.equal(usefulLife(view), '96');

        await pickCategory(view, LAND);
        assert.equal(usefulLife(view), '');
    });

    it('tetap mengikuti kategori setelah kolom lain diisi lalu dikosongkan', async () => {
        const view = renderForm(null);
        await pickCategory(view, IT);
        await type(view, 'name', 'Laptop');
        await type(view, 'name', '');

        await pickCategory(view, VEHICLE);
        assert.equal(usefulLife(view), '96');
    });

    it('tidak menimpa angka yang diketik pengguna, termasuk 0', async () => {
        for (const typed of ['60', '0']) {
            const before = renderForm(null);
            await type(before, 'useful_life_months', typed);
            await pickCategory(before, IT);
            assert.equal(usefulLife(before), typed);

            const after = renderForm(null);
            await pickCategory(after, IT);
            await type(after, 'useful_life_months', typed);
            await pickCategory(after, VEHICLE);
            assert.equal(usefulLife(after), typed);
        }
    });

    it('mengisi lagi bila angkanya dikosongkan pengguna', async () => {
        const view = renderForm(null);
        await type(view, 'useful_life_months', '60');
        await type(view, 'useful_life_months', '');

        await pickCategory(view, IT);
        assert.equal(usefulLife(view), '36');
    });

    it('tidak mengubah aset yang sudah ada', async () => {
        for (const useful_life_months of [48, null]) {
            const view = renderForm({ ...asset, useful_life_months });
            await pickCategory(view, IT);
            assert.equal(
                usefulLife(view),
                useful_life_months ? String(useful_life_months) : '',
            );
        }
    });
});

describe('templat impor aset', () => {
    it('memuat kolom penyusutan setelah kolom lama', () => {
        ui.renderToStaticMarkup(ui.createElement(ui.AssetsPage));
        const headers = globalThis.__captured.importDialog.templateHeaders;

        assert.equal(headers.indexOf('notes'), 17);
        assert.deepEqual(headers.slice(18), [
            'depreciation_method',
            'depreciation_start_date',
            'useful_life_months',
            'salvage_value',
            'depreciation_expense_account',
            'accumulated_depr_account',
        ]);
    });
});
