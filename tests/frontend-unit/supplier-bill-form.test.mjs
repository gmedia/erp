// Tag proyek pada baris tagihan pemasok dan label pilihan Penerimaan Barang (#2016).
//
// Form dan dialog baris yang asli dirender ke string, lalu disubmit lewat react-hook-form dan schema Zod-nya.
// Hanya kerangka dialog dan AsyncSelectField yang diganti, untuk menangkap form serta props select.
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
const outDir = mkdtempSync(join(tmpdir(), 'supplier-bill-form-'));

const FORM_SHELL = `
    import { createElement } from 'react';
    import { FormProvider } from 'react-hook-form';
    const shell = (submitProp) => (props) => {
        globalThis.__captured.submit = () =>
            props.form.handleSubmit(props[submitProp], (errors) => {
                throw new Error('Form tidak valid: ' + Object.keys(errors));
            })();
        return createElement(FormProvider, props.form, props.children);
    };`;

const STUBS = {
    '@/components/common/EntityForm': `${FORM_SHELL}
        export default shell('onSubmit');`,
    '@/components/common/ItemFormDialog': `${FORM_SHELL}
        export const ItemFormDialogShell = shell('onSave');
        export const ItemAccountSelectField = () => null;`,
    '@/components/common/AsyncSelectField': `
        export default function AsyncSelectField(props) {
            globalThis.__captured.selects[props.name] = props;
            return null;
        }`,
    '@/contexts/i18n-context': `
        const translation = { t: (key) => key, locale: 'id' };
        export const useTranslation = () => translation;
        export const useOptionalTranslation = () => translation;`,
    '@/components/fx/CurrencySelectField': `
        export const CurrencySelectField = () => null;`,
};

const stubPlugin = {
    name: 'stub',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: /^(@\/|\.\/)/ }, (args) => {
            if (args.path in STUBS) {
                return { path: args.path, namespace: 'stub' };
            }
            // Dialog baris diuji terpisah; di dalam form ia akan menimpa form yang ditangkap.
            if (
                args.path === './SupplierBillItemFormDialog' &&
                args.importer.endsWith('SupplierBillForm.tsx')
            ) {
                return { path: 'item-dialog', namespace: 'stub' };
            }
            return undefined;
        });
        pluginBuild.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
            contents:
                STUBS[args.path] ??
                'export const SupplierBillItemFormDialog = () => null;',
            loader: 'js',
            resolveDir: root,
        }));
    },
};

let ui;

before(async () => {
    const outfile = join(outDir, 'supplier-bill-form.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { SupplierBillForm } from '@/components/supplier-bills/SupplierBillForm';
                export { SupplierBillItemFormDialog } from '@/components/supplier-bills/SupplierBillItemFormDialog';`,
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
    globalThis.__captured = { selects: {}, submit: null };
});

// Bentuk baris dari GET /api/supplier-bills/{ulid}.
const taggedItem = {
    id: 71,
    purchase_order_item_id: null,
    product_id: 31,
    product_name: 'Kabel Cat6 305 m',
    account_id: 12,
    account_name: 'Beban Material Proyek',
    description: 'Kabel jaringan Cat6',
    quantity: '4.00',
    unit_price: '100000.00',
    discount_percent: '0.00',
    tax_percent: '11.00',
    line_total: '444000.00',
    goods_receipt_item_id: null,
    project_id: 5,
    project_task_id: 9,
    notes: null,
};

const bill = (items) => ({
    id: 3,
    bill_number: 'BILL-2026-0003',
    supplier: { id: 1, name: 'PT Sumber Kabel' },
    branch: { id: 1, name: 'Kantor Pusat' },
    department: null,
    fiscal_year: { id: 1, name: '2026' },
    purchase_order: null,
    goods_receipt: { id: 8, gr_number: 'GR-2026-0008' },
    bill_date: '2026-03-15',
    due_date: '2026-04-14',
    currency: 'IDR',
    exchange_rate: '1.000000',
    status: 'draft',
    items,
});

const render = (component, props) => {
    ui.renderToStaticMarkup(
        ui.createElement(component, {
            open: true,
            onOpenChange: () => {},
            ...props,
        }),
    );
    return globalThis.__captured;
};

const submitBill = async (items) => {
    let payload;
    await render(ui.SupplierBillForm, {
        entity: bill(items),
        onSubmit: (data) => {
            payload = data;
        },
    }).submit();
    return payload.items;
};

const submitLine = async (item) => {
    let saved;
    await render(ui.SupplierBillItemFormDialog, {
        item,
        onSave: (data) => {
            saved = data;
        },
    }).submit();
    return saved;
};

const tags = ({ project_id, project_task_id }) => [project_id, project_task_id];

describe('tag proyek pada baris tagihan pemasok', () => {
    it('ikut terkirim per baris saat draf disimpan', async () => {
        const items = await submitBill([
            taggedItem,
            { ...taggedItem, id: 72, project_id: 6, project_task_id: null },
            { ...taggedItem, id: 73, project_id: null, project_task_id: null },
        ]);

        assert.deepEqual(items.map(tags), [
            ['5', '9'],
            ['6', ''],
            ['', ''],
        ]);
    });

    it('tetap ada setelah baris disimpan lewat dialog', async () => {
        const saved = await submitLine({
            product_id: '31',
            account_id: '12',
            description: 'Kabel jaringan Cat6 biru',
            quantity: 3,
            unit_price: 100000,
            project_id: '5',
            project_task_id: '9',
        });

        assert.equal(saved.description, 'Kabel jaringan Cat6 biru');
        assert.deepEqual(tags(saved), ['5', '9']);
    });
});

describe('pilihan Penerimaan Barang pada form tagihan pemasok', () => {
    // Tanpa labelFn, AsyncSelect membaca `name`, yang tidak dikirim /api/goods-receipts.
    const optionLabel = (option) => {
        const { labelFn = (item) => item.name } = render(ui.SupplierBillForm, {
            entity: null,
            onSubmit: () => {},
        }).selects.goods_receipt_id;
        return labelFn(option);
    };

    it('menampilkan nomor penerimaan', () => {
        assert.equal(
            optionLabel({ id: 8, gr_number: 'GR-2026-0008' }),
            'GR-2026-0008',
        );
    });

    it('tidak kosong untuk penerimaan tanpa nomor', () => {
        assert.equal(optionLabel({ id: 8, gr_number: null }), '#8');
    });
});
