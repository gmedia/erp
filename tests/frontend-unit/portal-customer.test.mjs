// Unit test helper murni portal pelanggan (T5B-PR3, #1294).
//
// Komponen portal memakai shadcn/React dan tidak punya runner DOM di repo ini;
// fungsi murni diuji dengan `node:test` + esbuild (pola sama dengan test
// frontend-unit lain). Alur klik/rendering dicakup E2E Playwright.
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
const outDir = mkdtempSync(join(tmpdir(), 'portal-customer-'));

let formatModule;
let storageModule;
let queryCacheModule;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'portal-format': 'resources/js/lib/portal/format.ts',
            'portal-query-cache': 'resources/js/lib/portal/query-cache.ts',
            'portal-token-storage': 'resources/js/lib/portal-token-storage.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    formatModule = await import(
        pathToFileURL(join(outDir, 'portal-format.js')).href
    );
    queryCacheModule = await import(
        pathToFileURL(join(outDir, 'portal-query-cache.js')).href
    );
    storageModule = await import(
        pathToFileURL(join(outDir, 'portal-token-storage.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('portalStatusVariant', () => {
    it('maps paid/settled/delivered states to success', () => {
        for (const status of [
            'paid',
            'succeeded',
            'overpaid_settled',
            'delivered',
            'reconciled',
        ]) {
            assert.equal(formatModule.portalStatusVariant(status), 'success');
        }
    });

    it('maps overdue/expired/failed/cancelled states to destructive-soft', () => {
        for (const status of ['overdue', 'expired', 'failed', 'cancelled']) {
            assert.equal(
                formatModule.portalStatusVariant(status),
                'destructive-soft',
            );
        }
    });

    it('maps in-progress states to warning and unknown to neutral', () => {
        assert.equal(
            formatModule.portalStatusVariant('awaiting_payment'),
            'warning',
        );
        assert.equal(formatModule.portalStatusVariant('dispatched'), 'warning');
        assert.equal(formatModule.portalStatusVariant('draft'), 'neutral');
        assert.equal(
            formatModule.portalStatusVariant('something_new'),
            'neutral',
        );
    });

    it('builds the translation key used by the portal badge', () => {
        assert.equal(
            formatModule.portalStatusKey('awaiting_payment'),
            'portal_ui.status_awaiting_payment',
        );
    });
});

describe('paymentInstruction', () => {
    it('returns the VA number when the gateway issued a virtual account', () => {
        const result = formatModule.paymentInstruction({
            presentation_payload: { va_number: '8808123456789012' },
        });

        assert.deepEqual(result, {
            vaNumber: '8808123456789012',
            qrString: null,
        });
    });

    it('returns the QR string when the gateway issued QRIS', () => {
        const result = formatModule.paymentInstruction({
            presentation_payload: { qr_string: '00020101021226670016' },
        });

        assert.deepEqual(result, {
            vaNumber: null,
            qrString: '00020101021226670016',
        });
    });

    it('never treats empty strings or a missing payload as an instruction', () => {
        assert.deepEqual(
            formatModule.paymentInstruction({
                presentation_payload: { va_number: '', qr_string: '' },
            }),
            { vaNumber: null, qrString: null },
        );
        assert.deepEqual(formatModule.paymentInstruction(null), {
            vaNumber: null,
            qrString: null,
        });
    });
});

describe('principalAmount', () => {
    it('subtracts the customer surcharge from the requested total', () => {
        assert.equal(
            formatModule.principalAmount('1110000.00', '0.00'),
            '1110000.00',
        );
        assert.equal(
            formatModule.principalAmount('1115000.00', '5000.00'),
            '1110000.00',
        );
    });

    it('keeps two decimal places without floating point drift', () => {
        assert.equal(formatModule.principalAmount('100.10', '0.05'), '100.05');
    });
});

describe('isInvoicePayable', () => {
    const invoice = {
        currency: 'IDR',
        status: 'sent',
        outstanding_amount: '1110000.00',
    };

    it('allows an open IDR invoice when a gateway is available', () => {
        assert.equal(formatModule.isInvoicePayable(invoice, true), true);
    });

    it('rejects paid/cancelled invoices, non-IDR invoices and zero balances', () => {
        assert.equal(
            formatModule.isInvoicePayable({ ...invoice, status: 'paid' }, true),
            false,
        );
        assert.equal(
            formatModule.isInvoicePayable(
                { ...invoice, status: 'cancelled' },
                true,
            ),
            false,
        );
        assert.equal(
            formatModule.isInvoicePayable(
                { ...invoice, currency: 'USD' },
                true,
            ),
            false,
        );
        assert.equal(
            formatModule.isInvoicePayable(
                { ...invoice, outstanding_amount: '0.00' },
                true,
            ),
            false,
        );
    });

    it('rejects every invoice when no gateway is active', () => {
        assert.equal(formatModule.isInvoicePayable(invoice, false), false);
        assert.equal(formatModule.isInvoicePayable(null, true), false);
    });
});

describe('deliveryTimeline', () => {
    it('marks prepared always, shipped when dispatched, delivered when delivered', () => {
        const timeline = formatModule.deliveryTimeline({
            status: 'delivered',
            delivery_date: '2026-12-01',
            shipped_at: '2026-12-02T10:00:00+00:00',
            delivered_at: '2026-12-03',
        });

        assert.deepEqual(
            timeline.map((entry) => [entry.step, entry.done]),
            [
                ['prepared', true],
                ['shipped', true],
                ['delivered', true],
            ],
        );
    });

    it('keeps later steps pending for a prepared delivery', () => {
        const timeline = formatModule.deliveryTimeline({
            status: 'draft',
            delivery_date: '2026-12-01',
            shipped_at: null,
            delivered_at: null,
        });

        assert.deepEqual(
            timeline.map((entry) => [entry.step, entry.done]),
            [
                ['prepared', true],
                ['shipped', false],
                ['delivered', false],
            ],
        );
    });

    it('keeps every step pending for a cancelled delivery', () => {
        const timeline = formatModule.deliveryTimeline({
            status: 'cancelled',
            delivery_date: '2026-12-01',
            shipped_at: '2026-12-02T10:00:00+00:00',
            delivered_at: '2026-12-03',
        });

        assert.deepEqual(
            timeline.map((entry) => [entry.step, entry.done]),
            [
                ['prepared', false],
                ['shipped', false],
                ['delivered', false],
            ],
        );
    });

    it('returns an empty timeline without a delivery', () => {
        assert.deepEqual(formatModule.deliveryTimeline(null), []);
    });
});

describe('portal token storage isolation', () => {
    it('uses a storage key distinct from the internal staff token', () => {
        assert.equal(
            storageModule.PORTAL_TOKEN_STORAGE_KEY,
            'portal_api_token',
        );
        assert.notEqual(storageModule.PORTAL_TOKEN_STORAGE_KEY, 'api_token');
        assert.notEqual(
            storageModule.PORTAL_ACCOUNT_STORAGE_KEY,
            storageModule.PORTAL_TOKEN_STORAGE_KEY,
        );
    });

    it('returns no session outside a browser environment', () => {
        assert.equal(storageModule.getPortalToken(), null);
        assert.equal(storageModule.getCachedPortalAccount(), null);
    });
});

describe('portal query cache isolation', () => {
    it('matches customer and vendor portal keys but not internal caches', () => {
        assert.equal(
            queryCacheModule.isPortalQueryKey(['portal', 'summary']),
            true,
        );
        assert.equal(
            queryCacheModule.isPortalQueryKey(['portal-vendor', 'bills']),
            true,
        );
        assert.equal(
            queryCacheModule.isPortalQueryKey(['public-branding']),
            false,
        );
        assert.equal(queryCacheModule.isPortalQueryKey(['dashboard']), false);
        assert.equal(queryCacheModule.isPortalQueryKey([]), false);
    });

    it('evicts every portal query when the active account changes', () => {
        const removed = [];
        const fakeClient = {
            removeQueries: ({ predicate }) => {
                const keys = [
                    ['portal', 'cust-a-ulid', 'summary'],
                    ['portal-vendor', 'supp-b-ulid', 'bills'],
                    ['public-branding'],
                    ['dashboard'],
                ];

                for (const queryKey of keys) {
                    if (predicate({ queryKey })) {
                        removed.push(queryKey[0]);
                    }
                }
            },
        };

        queryCacheModule.clearPortalQueryCache(fakeClient);

        assert.deepEqual(removed, ['portal', 'portal-vendor']);
    });
});
