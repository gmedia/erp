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

async function useIndonesianDarkTheme(page: Page) {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
        localStorage.setItem('appearance', 'dark');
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

/**
 * The help surface is portaled, so it renders as a sibling of the dialog.
 * Assert the point at its centre hit-tests to the surface itself instead of
 * the dialog. Polling also waits for the open transition to settle before the
 * screenshot is captured.
 */
async function expectPaintedOnTop(page: Page, testId: string) {
    const surface = page.getByTestId(testId);
    await expect(surface).toBeVisible();

    await expect
        .poll(async () => {
            const box = await surface.boundingBox();
            if (!box) {
                return false;
            }

            return page.evaluate(
                ({ x, y, id }) => {
                    const element = document.elementFromPoint(x, y);
                    return Boolean(element?.closest(`[data-testid="${id}"]`));
                },
                {
                    x: box.x + box.width / 2,
                    y: box.y + box.height / 2,
                    id: testId,
                },
            );
        })
        .toBe(true);
}

/**
 * The popover must settle fully opaque before a screenshot: wait for any
 * running animations to finish, then assert the computed opacity is 1 so the
 * form behind it cannot bleed through.
 */
async function expectFullyOpaque(page: Page, testId: string) {
    const popover = page.getByTestId(testId);
    await popover.evaluate((element) =>
        Promise.all(element.getAnimations().map((animation) => animation.finished)),
    );
    await expect(popover).toHaveCSS('opacity', '1');
}

/**
 * The sticky dialog footer must not paint over the popover: the point at the
 * popover centre has to hit the popover, never a footer button.
 */
async function expectPopoverAboveFooter(page: Page, testId: string) {
    const centreHit = await page.getByTestId(testId).evaluate((element, id) => {
        const box = element.getBoundingClientRect();
        const hit = document.elementFromPoint(
            box.left + box.width / 2,
            box.top + box.height / 2,
        );

        return {
            hitsPopover: Boolean(hit?.closest(`[data-testid="${id}"]`)),
            hitsFooter: Boolean(hit?.closest('[data-slot="dialog-footer"]')),
        };
    }, testId);

    expect(centreHit.hitsPopover).toBe(true);
    expect(centreHit.hitsFooter).toBe(false);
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
        await expect(tooltip).toContainText(/rusak|kedaluwarsa|susut/i);
        await expectPaintedOnTop(
            page,
            'help-hint-tooltip-inventory.adjustment_type',
        );
        await expect(
            page.getByTestId('help-hint-popover-inventory.adjustment_type'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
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
        await expect(tooltip).toContainText(/jatuh tempo/i);
        await expectPaintedOnTop(
            page,
            'help-hint-tooltip-payables.bill_due_date',
        );
        await expect(
            page.getByTestId('help-hint-popover-payables.bill_due_date'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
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

        await expectPaintedOnTop(page, 'help-hint-popover-assets.location');
        await expect(
            page.getByTestId('help-hint-tooltip-assets.location'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
        await capture(page, 'asset-location');
    });

    test('dark theme hover explains the stock adjustment type', async ({
        page,
    }) => {
        await useIndonesianDarkTheme(page);
        const dialog = await openAddDialog(
            page,
            '/stock-adjustments',
            '/api/stock-adjustments',
        );

        const hint = dialog.getByTestId('help-hint-inventory.adjustment_type');
        await expect(hint).toBeVisible();

        await hint.hover();

        await expectPaintedOnTop(
            page,
            'help-hint-tooltip-inventory.adjustment_type',
        );
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
        await capture(page, 'stock-adjustment-type-dark');
    });
});

test.describe('Contextual help hints on mobile (#664)', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    test('mobile 390 tap opens only the asset location popover', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        const dialog = await openAddDialog(page, '/assets', '/api/assets');

        const hint = dialog.getByTestId('help-hint-assets.location');
        await expect(hint).toBeVisible();

        await hint.tap();

        await expectPaintedOnTop(page, 'help-hint-popover-assets.location');
        await expectFullyOpaque(page, 'help-hint-popover-assets.location');
        await expectPopoverAboveFooter(
            page,
            'help-hint-popover-assets.location',
        );

        // Touch devices must not render the hover tooltip at all.
        await expect(
            page.getByTestId('help-hint-tooltip-assets.location'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
        await capture(page, 'mobile-asset-location');
    });

    test('mobile 390 tap opens the stock adjustment type popover above the sticky footer', async ({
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

        await hint.tap();

        await expectPaintedOnTop(
            page,
            'help-hint-popover-inventory.adjustment_type',
        );
        await expectFullyOpaque(
            page,
            'help-hint-popover-inventory.adjustment_type',
        );
        await expectPopoverAboveFooter(
            page,
            'help-hint-popover-inventory.adjustment_type',
        );
        await expect(
            page.getByTestId('help-hint-tooltip-inventory.adjustment_type'),
        ).toHaveCount(0);
        await expect(
            page.locator('[data-radix-popper-content-wrapper]'),
        ).toHaveCount(1);
        await capture(page, 'mobile-stock-adjustment-type');
    });
});
