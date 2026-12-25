// Logika uang muka pelanggan: usulan nilai pemakaian dan aksi yang tersedia per status.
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
const outDir = mkdtempSync(join(tmpdir(), 'customer-down-payment-helpers-'));

let helpers;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            helpers:
                'resources/js/pages/customer-down-payments/customer-down-payments-helpers.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    helpers = await import(pathToFileURL(join(outDir, 'helpers.js')).href);
});

after(() => rmSync(outDir, { recursive: true, force: true }));

describe('proposedApplyAmount', () => {
    it('uses the remaining down payment when it is smaller than the invoice balance', () => {
        assert.equal(
            helpers.proposedApplyAmount('2000000.00', '5000000.00'),
            '2000000.00',
        );
    });

    it('uses the invoice balance when it is smaller than the remaining down payment', () => {
        assert.equal(
            helpers.proposedApplyAmount('5000000.00', '1250000.50'),
            '1250000.50',
        );
    });

    it('keeps the exact amount when both are equal', () => {
        assert.equal(
            helpers.proposedApplyAmount('750000.00', '750000.00'),
            '750000.00',
        );
    });

    it('compares large amounts without losing precision', () => {
        assert.equal(
            helpers.proposedApplyAmount('9999999999999.99', '9999999999999.98'),
            '9999999999999.98',
        );
        assert.equal(
            helpers.proposedApplyAmount('1234567890123.45', '1234567890123.46'),
            '1234567890123.45',
        );
    });

    it('never proposes a negative amount', () => {
        assert.equal(helpers.proposedApplyAmount('-10.00', '50.00'), '0.00');
        assert.equal(helpers.proposedApplyAmount('50.00', '0.00'), '0.00');
        assert.equal(helpers.proposedApplyAmount('', ''), '0.00');
    });
});

describe('allowedDownPaymentActions', () => {
    const allPermissions = { edit: true, delete: true };
    const noPermissions = { edit: false, delete: false };

    it('allows edit, confirm, and delete for a draft with full permissions', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions('draft', allPermissions, 'IDR'),
            ['edit', 'confirm', 'delete'],
        );
    });

    it('honours edit and delete permissions separately on a draft', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'draft',
                { edit: true, delete: false },
                'IDR',
            ),
            ['edit', 'confirm'],
        );
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'draft',
                { edit: false, delete: true },
                'IDR',
            ),
            ['delete'],
        );
        assert.deepEqual(
            helpers.allowedDownPaymentActions('draft', noPermissions, 'IDR'),
            [],
        );
    });

    it('allows apply and void for a confirmed IDR down payment', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'confirmed',
                allPermissions,
                'IDR',
            ),
            ['apply', 'void'],
        );
    });

    it('hides apply for a foreign currency down payment but still allows void', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'confirmed',
                allPermissions,
                'USD',
            ),
            ['void'],
        );
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'partially_applied',
                allPermissions,
                'USD',
            ),
            [],
        );
    });

    it('allows apply on a partially applied IDR down payment without void', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'partially_applied',
                allPermissions,
                'IDR',
            ),
            ['apply'],
        );
    });

    it('has no write actions for fully applied, void, or unknown statuses', () => {
        for (const status of ['fully_applied', 'void', 'unexpected']) {
            assert.deepEqual(
                helpers.allowedDownPaymentActions(
                    status,
                    allPermissions,
                    'IDR',
                ),
                [],
            );
        }
    });

    it('requires edit permission for every confirmed and partially applied action', () => {
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'confirmed',
                { edit: false, delete: true },
                'IDR',
            ),
            [],
        );
        assert.deepEqual(
            helpers.allowedDownPaymentActions(
                'partially_applied',
                { edit: false, delete: true },
                'IDR',
            ),
            [],
        );
    });
});

describe('canReverseAllocation and isForeignCurrency', () => {
    it('allows reversing only an active allocation by an editor', () => {
        assert.equal(helpers.canReverseAllocation('active', true), true);
        assert.equal(helpers.canReverseAllocation('active', false), false);
        assert.equal(helpers.canReverseAllocation('reversed', true), false);
    });

    it('treats only IDR as the base currency', () => {
        assert.equal(helpers.isForeignCurrency('IDR'), false);
        assert.equal(helpers.isForeignCurrency(' idr '), false);
        assert.equal(helpers.isForeignCurrency('USD'), true);
        assert.equal(helpers.isForeignCurrency('EUR'), true);
    });
});
