// Tautan pesanan dan surat jalan (#2006) serta produk dan satuan (#2009) pada baris faktur pelanggan.
//
// Jalur yang diuji sama dengan form edit: respons detail -> baris form -> dialog baris -> schema Zod -> payload.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'customer-invoice-source-links-'));

let invoiceItem;
let schemas;
let entityFormItem;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'customer-invoice-item': 'resources/js/utils/customer-invoice-item.ts',
            schemas: 'resources/js/utils/schemas.ts',
            'entity-form-item': 'resources/js/utils/entity-form-item.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        define: { 'import.meta.env': '{}' },
        logLevel: 'silent',
    });

    const load = (name) =>
        import(pathToFileURL(join(outDir, `${name}.js`)).href);
    invoiceItem = await load('customer-invoice-item');
    schemas = await load('schemas');
    entityFormItem = await load('entity-form-item');
});

after(() => rmSync(outDir, { recursive: true, force: true }));

// Bentuk baris dari GET /api/customer-invoices/{ulid}: produk dan satuan selalu berupa objek bersarang.
const detailItem = {
    id: 71,
    product: { id: 31, name: 'Kabel Cat6 305 m' },
    unit: { id: 4, name: 'Rol' },
    account_id: 12,
    account_name: 'Pendapatan Penjualan',
    description: 'Kabel jaringan Cat6',
    quantity: '4.00',
    unit_price: '100000.00',
    discount_percent: '0.00',
    tax_percent: '11.00',
    line_total: '444000.00',
    sales_order_item_id: 5,
    delivery_order_item_id: 9,
    notes: null,
};

const formPayloadItems = (items) =>
    schemas.customerInvoiceFormSchema
        .parse({
            customer_id: '1',
            branch_id: '1',
            fiscal_year_id: '1',
            invoice_date: '2026-03-15',
            due_date: '2026-04-14',
            currency: 'IDR',
            status: 'draft',
            items,
        })
        .items.map(entityFormItem.omitItemDisplayLabels);

const links = ({ sales_order_item_id, delivery_order_item_id }) => [
    sales_order_item_id,
    delivery_order_item_id,
];

describe('tautan pesanan dan surat jalan pada baris faktur', () => {
    it('ikut terkirim saat faktur disimpan tanpa membuka dialog baris', () => {
        const [item] = formPayloadItems([
            invoiceItem.customerInvoiceItemToFormData(detailItem),
        ]);

        assert.deepEqual(links(item), ['5', '9']);
    });

    it('tetap ada setelah kuantitas dan keterangan diubah lewat dialog baris', () => {
        const saved = schemas.customerInvoiceItemSchema.parse({
            ...invoiceItem.getCustomerInvoiceItemDefaults(
                invoiceItem.customerInvoiceItemToFormData(detailItem),
            ),
            quantity: 3,
            description: 'Kabel jaringan Cat6 biru',
        });
        const [item] = formPayloadItems([saved]);

        assert.deepEqual(links(item), ['5', '9']);
        assert.equal(item.quantity, 3);
        assert.equal(item.description, 'Kabel jaringan Cat6 biru');
    });

    it('kosong untuk baris baru dan untuk baris faktur tanpa pesanan', () => {
        const added = {
            ...invoiceItem.getCustomerInvoiceItemDefaults(null),
            account_id: '12',
            description: 'Ongkos kirim',
        };
        const manual = invoiceItem.customerInvoiceItemToFormData({
            ...detailItem,
            sales_order_item_id: null,
            delivery_order_item_id: null,
        });

        assert.equal(added.quantity, 1);
        assert.deepEqual(formPayloadItems([added, manual]).map(links), [
            ['', ''],
            ['', ''],
        ]);
    });
});

describe('produk dan satuan pada baris faktur', () => {
    const productUnit = ({ product_id, unit_id }) => [product_id, unit_id];

    it('ikut terkirim saat faktur disimpan tanpa membuka dialog baris', () => {
        const row = invoiceItem.customerInvoiceItemToFormData(detailItem);

        assert.equal(row.product_label, 'Kabel Cat6 305 m');
        assert.equal(row.unit_label, 'Rol');
        assert.deepEqual(formPayloadItems([row]).map(productUnit), [
            ['31', '4'],
        ]);
    });

    it('tetap ada setelah kuantitas diubah lewat dialog baris', () => {
        const saved = schemas.customerInvoiceItemSchema.parse({
            ...invoiceItem.getCustomerInvoiceItemDefaults(
                invoiceItem.customerInvoiceItemToFormData(detailItem),
            ),
            quantity: 3,
        });

        assert.deepEqual(formPayloadItems([saved]).map(productUnit), [
            ['31', '4'],
        ]);
    });

    it('kosong untuk baris tanpa produk dan satuan', () => {
        const manual = invoiceItem.customerInvoiceItemToFormData({
            ...detailItem,
            product: { id: null, name: null },
            unit: { id: null, name: null },
        });

        assert.equal(manual.product_label, '');
        assert.equal(manual.unit_label, '');
        assert.deepEqual(formPayloadItems([manual]).map(productUnit), [
            ['', ''],
        ]);
    });
});
