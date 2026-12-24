// Label pilihan Purchase Order dan Penerimaan Barang pada filter dan form penerimaan serta retur pemasok (#2030),
// dan pilihan stok opname pada filter Laporan Selisih Stok Opname (#2060).
//
// Filter dan form yang asli dirender ke string. Hanya AsyncSelect yang diganti, untuk menangkap props select,
// beserta kerangka dialog dan dialog baris yang tidak relevan di sini.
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
const outDir = mkdtempSync(join(tmpdir(), 'purchasing-option-labels-'));

const ASYNC_SELECT = `
    export function AsyncSelect(props) {
        globalThis.__selects[props.url] = props;
        return null;
    }`;

const STUBS = {
    '@/components/common/AsyncSelect': ASYNC_SELECT,
    './AsyncSelect': ASYNC_SELECT,
    '@/components/common/EntityForm': `
        import { createElement } from 'react';
        import { FormProvider } from 'react-hook-form';
        export default function EntityForm(props) {
            return createElement(FormProvider, props.form, props.children);
        }`,
    '@/contexts/i18n-context': `
        const translation = { t: (key) => key, locale: 'id' };
        export const useTranslation = () => translation;
        export const useOptionalTranslation = () => translation;`,
    './GoodsReceiptItemFormDialog': `
        export const GoodsReceiptItemFormDialog = () => null;`,
    './SupplierReturnItemFormDialog': `
        export const SupplierReturnItemFormDialog = () => null;`,
};

const stubPlugin = {
    name: 'stub',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: /^(@\/|\.\/)/ }, (args) =>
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
    const outfile = join(outDir, 'purchasing-option-labels.cjs');
    await build({
        absWorkingDir: root,
        stdin: {
            contents: `
                export { createElement } from 'react';
                export { renderToStaticMarkup } from 'react-dom/server';
                export { createGoodsReceiptFilterFields } from '@/components/goods-receipts/GoodsReceiptFilters';
                export { GoodsReceiptForm } from '@/components/goods-receipts/GoodsReceiptForm';
                export { createInventoryStocktakeVarianceFilterFields } from '@/components/reports/inventory-stocktake-variance/Filters';
                export { createSupplierReturnFilterFields } from '@/components/supplier-returns/SupplierReturnFilters';
                export { SupplierReturnForm } from '@/components/supplier-returns/SupplierReturnForm';`,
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
    delete globalThis.__selects;
    rmSync(outDir, { recursive: true, force: true });
});

beforeEach(() => {
    globalThis.__selects = {};
});

const renderFilter = (fields, name) =>
    ui.renderToStaticMarkup(
        fields.find((field) => field.name === name).component,
    );

const renderForm = (component) =>
    ui.renderToStaticMarkup(
        ui.createElement(component, {
            open: true,
            onOpenChange: () => {},
            onSubmit: () => {},
            entity: null,
        }),
    );

const PURCHASE_ORDER = {
    url: '/api/purchase-orders',
    numbered: { id: 12, po_number: 'PO-2026-0012' },
    unnumbered: { id: 12, po_number: null },
    number: 'PO-2026-0012',
    reference: '#12',
};

const GOODS_RECEIPT = {
    url: '/api/goods-receipts',
    numbered: { id: 8, gr_number: 'GR-2026-0008' },
    unnumbered: { id: 8, gr_number: null },
    number: 'GR-2026-0008',
    reference: '#8',
};

const INVENTORY_STOCKTAKE = {
    url: '/api/inventory-stocktakes',
    numbered: { id: 5, stocktake_number: 'SO-2026-0005' },
    unnumbered: { id: 5, stocktake_number: null },
    number: 'SO-2026-0005',
    reference: '#5',
};

const SELECTS = [
    [
        'filter Purchase Order pada penerimaan barang',
        PURCHASE_ORDER,
        () =>
            renderFilter(
                ui.createGoodsReceiptFilterFields(),
                'purchase_order_id',
            ),
    ],
    [
        'filter Purchase Order pada retur pemasok',
        PURCHASE_ORDER,
        () =>
            renderFilter(
                ui.createSupplierReturnFilterFields(),
                'purchase_order_id',
            ),
    ],
    [
        'filter Penerimaan Barang pada retur pemasok',
        GOODS_RECEIPT,
        () =>
            renderFilter(
                ui.createSupplierReturnFilterFields(),
                'goods_receipt_id',
            ),
    ],
    [
        'form penerimaan barang, pilihan Purchase Order',
        PURCHASE_ORDER,
        () => renderForm(ui.GoodsReceiptForm),
    ],
    [
        'form retur pemasok, pilihan Purchase Order',
        PURCHASE_ORDER,
        () => renderForm(ui.SupplierReturnForm),
    ],
    [
        'form retur pemasok, pilihan Penerimaan Barang',
        GOODS_RECEIPT,
        () => renderForm(ui.SupplierReturnForm),
    ],
    [
        'filter stok opname pada laporan selisih stok opname',
        INVENTORY_STOCKTAKE,
        () =>
            renderFilter(
                ui.createInventoryStocktakeVarianceFilterFields(),
                'inventory_stocktake_id',
            ),
    ],
];

for (const [title, source, render] of SELECTS) {
    describe(title, () => {
        // Tanpa labelFn, AsyncSelect membaca `name`, yang tidak dikirim ketiga endpoint ini.
        const optionLabel = (option) => {
            render();
            const { labelFn = (item) => item.name } =
                globalThis.__selects[source.url];
            return labelFn(option);
        };

        it('menampilkan nomor dokumen', () => {
            assert.equal(optionLabel(source.numbered), source.number);
        });

        it('menampilkan #id untuk dokumen tanpa nomor', () => {
            assert.equal(optionLabel(source.unnumbered), source.reference);
        });
    });
}
