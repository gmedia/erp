import { readFile } from 'node:fs/promises';

import { expect, test } from '@playwright/test';

import { login } from '../helpers';
import {
    api,
    checkpoint,
    createFixture,
    fillScan,
    openScanner,
    pickOption,
    provokeConflict,
    resolveWith,
    scanBody,
    syncOutbox,
    type Row,
} from './rf-helpers';

const OUTBOX_KEY = 'erp.wms.rf.outbox.v1';

test.describe('WMS offline RF scanner', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'en'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('offline putaway queues, survives reload, syncs', async ({
        page,
        context,
    }) => {
        const fx = await createFixture(page);
        await openScanner(page, fx);
        await fillScan(page, fx, '24', 'Putaway');

        await context.setOffline(true);
        await expect(page.getByText('Working offline')).toBeVisible();
        await page.getByTestId('rf-add-outbox').click();
        await expect(page.getByTestId('rf-outbox-entry')).toHaveAttribute(
            'data-status',
            'pending',
        );
        const stored = await page.evaluate(
            (key) => JSON.parse(localStorage.getItem(key) ?? '[]'),
            OUTBOX_KEY,
        );
        expect(stored).toMatchObject([
            {
                status: 'pending',
                payload: {
                    operation_type: 'putaway',
                    warehouse_id: fx.warehouse.id,
                    warehouse_bin_id: fx.binA.id,
                    product_id: fx.product.id,
                    quantity: '24',
                    scanned_barcode: fx.binA.barcode,
                },
            },
        ]);

        await context.setOffline(false);
        await page.reload();
        const entry = page.getByTestId('rf-outbox-entry');
        await expect(entry).toHaveAttribute('data-status', 'pending');
        await expect(entry).toContainText(fx.binA.code);

        const response = await syncOutbox(page);
        expect(response.status()).toBe(201);
        expect(((await response.json()) as { data: Row }).data).toMatchObject({
            status: 'applied',
            operation_type: 'putaway',
            warehouse_bin_id: fx.binA.id,
            applied_qty: '24.0000',
        });
        await expect(page.getByTestId('rf-outbox-empty')).toBeVisible();
        await expect(page.getByText('Synced 1 operation(s).')).toBeVisible();
    });

    test('409 conflict resolves via alternate bin', async ({ page }) => {
        const fx = await createFixture(page, { a: '5', b: '9' });
        const dialog = await provokeConflict(page, fx);
        const original = await page
            .getByTestId('rf-outbox-entry')
            .getAttribute('data-client-operation-id');
        const alternate = dialog.getByTestId('rf-conflict-alternate');
        await expect(alternate).toHaveCount(1);
        await expect(alternate).toContainText(fx.binB.code);
        await expect(alternate.getByText('9', { exact: true })).toBeVisible();

        const data = await resolveWith(
            page,
            alternate.getByTestId('rf-use-alternate'),
        );
        expect(data).toMatchObject({
            status: 'applied',
            warehouse_bin_id: fx.binB.id,
            requested_qty: '8.0000',
            applied_qty: '8.0000',
            resolution_strategy: 'use_alternate',
            supersedes_operation_id: original,
        });
        await expect(page.getByTestId('rf-outbox-empty')).toBeVisible();
    });

    test('409 conflict resolves via partial pick', async ({ page }) => {
        const fx = await createFixture(page, { a: '5' });
        const dialog = await provokeConflict(page, fx);
        await expect(
            dialog.getByText('No alternate bin/lot with available stock'),
        ).toBeVisible();

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(page.getByTestId('rf-outbox-entry')).toHaveAttribute(
            'data-status',
            'conflict',
        );
        await page.getByTestId('rf-outbox-resolve').click();

        const data = await resolveWith(
            page,
            dialog.getByTestId('rf-partial-pick'),
        );
        expect(data).toMatchObject({
            warehouse_bin_id: fx.binA.id,
            requested_qty: '8.0000',
            applied_qty: '5.0000',
            shortfall_qty: '3.0000',
            resolution_strategy: 'partial_pick',
        });
        await expect(page.getByTestId('rf-outbox-empty')).toBeVisible();
    });

    test('GS1-128 scan fills form; ZPL label downloads', async ({ page }) => {
        const fx = await createFixture(page);
        await openScanner(page, fx);
        const gtin14 = `0${fx.product.code}`;
        const barcode = page.getByTestId('rf-barcode-input');
        const summary = page.getByTestId('rf-gs1-summary');

        await barcode.fill(`(01)${gtin14}(17)271231(10)LOT-26A(30)48`);
        await expect(summary).toHaveAttribute('data-gs1-valid', 'true');
        for (const [field, text] of [
            ['gtin', gtin14],
            ['lot', 'LOT-26A'],
            ['expiry', '31/12/2027'],
            ['quantity', '48'],
        ]) {
            await expect(page.getByTestId(`rf-gs1-${field}`)).toHaveText(text);
        }
        await expect(page.getByTestId('rf-quantity-input')).toHaveValue('48');
        await expect(page.getByTestId('rf-product-select')).toContainText(
            fx.product.name,
        );

        const badDigit = (Number(gtin14[13]) + 1) % 10;
        await barcode.fill(`(01)${gtin14.slice(0, 13)}${badDigit}(10)LOT-26A`);
        await expect(summary).toHaveAttribute('data-gs1-valid', 'false');

        await pickOption(page, 'rf-label-target-select', fx.binA.code);
        const labels = (format: string) =>
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/wms/labels') &&
                    r.url().includes(`format=${format}`),
            );
        const dialog = page.getByTestId('zpl-label-dialog');
        const preview = dialog.getByTestId('zpl-preview');
        const [first] = await Promise.all([
            labels('4x2'),
            page.getByTestId('rf-open-label-dialog').click(),
        ]);
        expect(first.status()).toBe(200);
        await expect(preview).toContainText('^XA');
        await expect(preview).toContainText(`BIN ${fx.binA.code}`);
        await expect(preview).toContainText(`HRI ${fx.binA.barcode}`);

        await Promise.all([
            labels('4x6'),
            pickOption(page, 'zpl-format-select', '4x6'),
        ]);
        const zpl = (await preview.textContent()) ?? '';
        expect(zpl).toContain('^XZ');
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            dialog.getByTestId('zpl-download').click(),
        ]);
        expect(download.suggestedFilename()).toBe(
            `bin-${fx.binA.code}-4x6.zpl`,
        );
        expect(await readFile(await download.path(), 'utf8')).toBe(zpl);
    });

    test('batch endpoint applies, replays, reports 409', async ({ page }) => {
        const fx = await createFixture(page, { a: '5' });
        const putaway = scanBody(fx, fx.binA, 'putaway', '12');
        const overPick = scanBody(fx, fx.binA, 'pick', '30');

        const result = await api<{ results: Row[]; summary: Row }>(
            page,
            '/api/wms/offline-scans/batch',
            { operations: [putaway, overPick, putaway] },
        );
        expect(result.summary).toEqual({
            total: 3,
            applied: 1,
            replayed: 1,
            conflict: 1,
            failed: 0,
        });
        expect(result.results).toMatchObject([
            { status: 201, outcome: 'applied' },
            {
                status: 409,
                outcome: 'conflict',
                error_code: 'wms.offline_stock_conflict',
                details: {
                    requested_qty: '30.0000',
                    available_qty: '17.0000',
                    shortfall_qty: '13.0000',
                },
            },
            { status: 200, outcome: 'replayed' },
        ]);
    });

    for (const scheme of ['light', 'dark'] as const) {
        test(`mobile ${scheme}: no horizontal overflow`, async ({
            page,
        }, info) => {
            await page.setViewportSize({ width: 390, height: 844 });
            await page.emulateMedia({ colorScheme: scheme });
            const fx = await createFixture(page, { a: '5', b: '9' });
            await openScanner(page, fx);
            await checkpoint(page, info, scheme, 'form');

            const gtin14 = `0${fx.product.code}`;
            await page
                .getByTestId('rf-barcode-input')
                .fill(`(01)${gtin14}(17)271231(10)LOT-26A(30)8`);
            await expect(page.getByTestId('rf-product-select')).toContainText(
                fx.product.name,
            );
            await pickOption(page, 'rf-bin-select', fx.binA.code);
            await checkpoint(page, info, scheme, 'gs1-scan');

            await page.getByTestId('rf-add-outbox').click();
            await expect(page.getByTestId('rf-outbox-entry')).toBeVisible();
            await checkpoint(page, info, scheme, 'outbox');

            expect((await syncOutbox(page)).status()).toBe(409);
            const dialog = page.getByTestId('rf-conflict-dialog');
            await expect(dialog).toBeVisible();
            await checkpoint(page, info, scheme, 'conflict-dialog');

            await dialog.getByTestId('rf-remove-conflict').click();
            await expect(page.getByTestId('rf-outbox-empty')).toBeVisible();
        });
    }
});
