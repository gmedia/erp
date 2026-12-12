// Unit test helper murni portal vendor (T5B-PR5, #1296).
//
// Kontrak backend T5B-PR4: nominal string desimal, lampiran berupa token
// `attachment_upload_id`, path upload portal memakai base path sendiri.
// Setiap test mandiri.
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'portal-vendor-'));

let mod;
let routeMod;
let helpMod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            helpers: 'resources/js/lib/portal-vendor.ts',
            'page-help-map': 'resources/js/lib/page-help-map.ts',
            'portal-route': 'resources/js/lib/portal/route.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'helpers.js')).href);
    routeMod = await import(
        pathToFileURL(join(outDir, 'portal-route.js')).href
    );
    helpMod = await import(
        pathToFileURL(join(outDir, 'page-help-map.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('buildVendorBillPayload', () => {
    it('mengirim FK numerik dan nominal string desimal sesuai request backend', () => {
        const payload = mod.buildVendorBillPayload({
            purchaseOrderId: 42,
            supplierInvoiceNumber: '  INV-001  ',
            supplierInvoiceDate: '2026-12-01',
            billDate: '2026-12-02',
            dueDate: '2027-01-01',
            paymentTerms: ' Net 30 ',
            notes: ' Catatan vendor ',
            attachmentUploadId: '01HZX3Q8M5N7R2T4V6W9Y0ABCD',
            items: [
                {
                    purchaseOrderItemId: 7,
                    quantity: '2.5',
                    unitPrice: '1000.00',
                    discountPercent: '1',
                    taxPercent: '11',
                    description: ' Baris PO ',
                },
            ],
        });

        assert.deepEqual(payload, {
            purchase_order_id: 42,
            supplier_invoice_number: 'INV-001',
            supplier_invoice_date: '2026-12-01',
            bill_date: '2026-12-02',
            due_date: '2027-01-01',
            payment_terms: 'Net 30',
            notes: 'Catatan vendor',
            attachment_upload_id: '01HZX3Q8M5N7R2T4V6W9Y0ABCD',
            items: [
                {
                    purchase_order_item_id: 7,
                    quantity: '2.5',
                    unit_price: '1000.00',
                    discount_percent: '1',
                    tax_percent: '11',
                    description: 'Baris PO',
                },
            ],
        });
    });

    it('mengosongkan field opsional dan memakai default 0 untuk diskon/pajak', () => {
        const payload = mod.buildVendorBillPayload({
            purchaseOrderId: 9,
            supplierInvoiceNumber: 'INV-009',
            supplierInvoiceDate: '',
            billDate: '2026-12-02',
            dueDate: '2026-12-31',
            paymentTerms: '',
            notes: '',
            attachmentUploadId: '01HZX3Q8M5N7R2T4V6W9Y0ABCD',
            items: [
                {
                    purchaseOrderItemId: 3,
                    quantity: '1',
                    unitPrice: '500',
                },
            ],
        });

        assert.equal(payload.supplier_invoice_date, null);
        assert.equal(payload.payment_terms, null);
        assert.equal(payload.notes, null);
        assert.deepEqual(payload.items, [
            {
                purchase_order_item_id: 3,
                quantity: '1',
                unit_price: '500',
                discount_percent: '0',
                tax_percent: '0',
                description: null,
            },
        ]);
    });
});

describe('portalVendorUploadPaths', () => {
    it('memakai base path portal vendor tanpa slash ganda', () => {
        const paths = mod.portalVendorUploadPaths(
            '/api/portal/v1/vendor/uploads/',
        );

        assert.equal(paths.init, '/api/portal/v1/vendor/uploads');
        assert.equal(
            paths.chunk('01HZX3Q8M5N7R2T4V6W9Y0ABCD', 2),
            '/api/portal/v1/vendor/uploads/01HZX3Q8M5N7R2T4V6W9Y0ABCD/chunks/2',
        );
        assert.equal(
            paths.complete('01HZX3Q8M5N7R2T4V6W9Y0ABCD'),
            '/api/portal/v1/vendor/uploads/01HZX3Q8M5N7R2T4V6W9Y0ABCD/complete',
        );
    });
});

describe('isVendorPortalAccount', () => {
    it('hanya menerima portal_type supplier', () => {
        assert.equal(
            mod.isVendorPortalAccount({ portal_type: 'supplier' }),
            true,
        );
        assert.equal(
            mod.isVendorPortalAccount({ portal_type: 'customer' }),
            false,
        );
        assert.equal(mod.isVendorPortalAccount(null), false);
    });
});

describe('canAcknowledgePurchaseOrder', () => {
    it('mengizinkan PO terbuka yang belum dikonfirmasi', () => {
        assert.equal(
            mod.canAcknowledgePurchaseOrder({
                status: 'confirmed',
                supplier_acknowledged_at: null,
            }),
            true,
        );
        assert.equal(
            mod.canAcknowledgePurchaseOrder({
                status: 'partially_received',
                supplier_acknowledged_at: null,
            }),
            true,
        );
    });

    it('menolak PO yang sudah dikonfirmasi atau tidak lagi terbuka', () => {
        assert.equal(
            mod.canAcknowledgePurchaseOrder({
                status: 'confirmed',
                supplier_acknowledged_at: '2026-12-01T00:00:00+00:00',
            }),
            false,
        );
        assert.equal(
            mod.canAcknowledgePurchaseOrder({
                status: 'fully_received',
                supplier_acknowledged_at: null,
            }),
            false,
        );
    });
});

describe('validasi desimal dan tanggal', () => {
    it('memvalidasi format desimal request', () => {
        assert.equal(mod.isValidPortalDecimal('10.25'), true);
        assert.equal(mod.isValidPortalDecimal('0'), true);
        assert.equal(mod.isValidPortalDecimal('10.255'), false);
        assert.equal(mod.isValidPortalDecimal('abc'), false);
        assert.equal(mod.isPositivePortalDecimal('0.00'), false);
        assert.equal(mod.isPositivePortalDecimal('0.01'), true);
    });

    it('membatasi persentase diskon/pajak pada rentang 0..100', () => {
        for (const value of ['0', '0.00', '12.5', '100', '100.00']) {
            assert.equal(mod.isPortalPercent(value), true);
        }

        for (const value of ['-1', '100.01', '101', '', 'abc', '1.234']) {
            assert.equal(mod.isPortalPercent(value), false);
        }
    });

    it('jatuh tempo tidak boleh sebelum tanggal tagihan', () => {
        assert.equal(
            mod.isPortalDateRangeValid('2026-12-02', '2026-12-02'),
            true,
        );
        assert.equal(
            mod.isPortalDateRangeValid('2026-12-02', '2026-12-01'),
            false,
        );
        assert.equal(mod.isPortalDateRangeValid('', '2026-12-01'), false);
    });
});

describe('ekstraksi error portal', () => {
    const axiosError = {
        isAxiosError: true,
        message: 'Request failed with status code 422',
        response: {
            data: {
                message: 'The given data was invalid.',
                errors: {
                    supplier_invoice_number: ['Nomor faktur wajib diisi.'],
                    'items.0.quantity': ['Kuantitas melebihi PO.'],
                },
            },
        },
    };

    it('mengambil pesan per field', () => {
        assert.deepEqual(mod.extractPortalFieldErrors(axiosError), {
            supplier_invoice_number: 'Nomor faktur wajib diisi.',
            'items.0.quantity': 'Kuantitas melebihi PO.',
        });
    });

    it('mengambil pesan pertama sebagai pesan utama', () => {
        assert.equal(
            mod.extractPortalErrorMessage(axiosError),
            'Nomor faktur wajib diisi.',
        );
        assert.equal(
            mod.extractPortalErrorMessage(new Error('Jaringan putus')),
            'Jaringan putus',
        );
    });
});

describe('portalStatusLabel', () => {
    it('memakai terjemahan status bila tersedia', () => {
        const translate = (key) =>
            key === 'status.partially_paid' ? 'Dibayar Sebagian' : key;

        assert.equal(
            mod.portalStatusLabel('partially_paid', translate),
            'Dibayar Sebagian',
        );
    });

    it('jatuh ke Title Case untuk status tak dikenal', () => {
        assert.equal(
            mod.portalStatusLabel('custom_state', (key) => key),
            'Custom State',
        );
    });
});

describe('portalHomePath', () => {
    it('mengarahkan tiap tipe akun ke ruang kerja portal yang sesuai', () => {
        assert.equal(routeMod.portalHomePath('customer'), '/portal/customer');
        assert.equal(routeMod.portalHomePath('supplier'), '/portal/vendor');
    });
});

describe('anchor bantuan halaman portal', () => {
    const doc = readFileSync(
        join(root, 'docs', 'user-guide-external-portals.md'),
        'utf8',
    );
    const anchors = new Set(
        [...doc.matchAll(/^#{2,6}\s+(.+)$/gm)].map(([, heading]) =>
            heading
                .toLowerCase()
                .replace(/[^\p{L}\p{N}\s-]/gu, '')
                .trim()
                .replace(/\s+/g, '-'),
        ),
    );

    for (const path of [
        '/portal/login',
        '/portal/customer',
        '/portal/vendor',
        '/portal-accounts',
    ]) {
        it(`memetakan ${path} ke anchor panduan yang valid`, () => {
            const target = helpMod.resolvePageHelpTarget(path);

            assert.equal(target.slug, 'external-portals');
            assert.notEqual(target.section, null);
            assert.equal(
                anchors.has(target.section),
                true,
                `anchor tidak ditemukan: ${target.section}`,
            );
        });
    }
});
