import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';

import { openModule } from '../helpers';

const shotDir = process.env.HELP_HINTS_SHOT_DIR;

async function useIndonesianLocale(page: Page) {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });
}

async function capture(page: Page, name: string) {
    if (!shotDir) {
        return;
    }

    mkdirSync(shotDir, { recursive: true });
    await page.screenshot({ path: join(shotDir, `${name}.png`) });
}

async function openAddDialog(page: Page, route: string, apiPath: string) {
    await openModule(page, route, apiPath);

    const addButton = page.getByRole('button', { name: /Add|Tambah/i });
    await expect(addButton).toBeVisible({ timeout: 15000 });
    await addButton.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

test.describe('Contextual help hints for operations (#664)', () => {
    test('desktop hover explains the stock adjustment type', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        const dialog = await openAddDialog(
            page,
            '/stock-adjustments',
            '/api/stock-adjustments',
        );

        const hint = dialog.getByTestId('help-hint-inventory.adjustment_type');
        await expect(hint).toBeVisible();

        await hint.hover();

        const tooltip = page.getByTestId(
            'help-hint-tooltip-inventory.adjustment_type',
        );
        await expect(tooltip).toBeVisible();
        await expect(tooltip).toContainText(/rusak|kedaluwarsa|susut/i);
        await capture(page, 'stock-adjustment-type');
    });

    test('desktop hover explains the supplier bill due date', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        const dialog = await openAddDialog(
            page,
            '/supplier-bills',
            '/api/supplier-bills',
        );

        const hint = dialog.getByTestId('help-hint-payables.bill_due_date');
        await expect(hint).toBeVisible();

        await hint.hover();

        const tooltip = page.getByTestId(
            'help-hint-tooltip-payables.bill_due_date',
        );
        await expect(tooltip).toBeVisible();
        await expect(tooltip).toContainText(/jatuh tempo/i);
        await capture(page, 'supplier-bill-due-date');
    });

    test('keyboard focus and Enter opens the asset location explanation', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        const dialog = await openAddDialog(page, '/assets', '/api/assets');

        const hint = dialog.getByTestId('help-hint-assets.location');
        await expect(hint).toBeVisible();

        await hint.focus();
        await page.keyboard.press('Enter');

        await expect(
            page.getByTestId('help-hint-popover-assets.location'),
        ).toBeVisible();
        await capture(page, 'asset-location');
    });
});

test.describe('Contextual help hints on mobile (#664)', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('mobile 390 tap opens the asset location explanation', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        const dialog = await openAddDialog(page, '/assets', '/api/assets');

        const hint = dialog.getByTestId('help-hint-assets.location');
        await expect(hint).toBeVisible();

        await hint.tap();

        await expect(
            page.getByTestId('help-hint-popover-assets.location'),
        ).toBeVisible();
        await capture(page, 'mobile-asset-location');
    });
});
