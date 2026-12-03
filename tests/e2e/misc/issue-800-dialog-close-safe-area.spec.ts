import { expect, test, type Locator, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/issue-800-dialog-close-safe-area';
const SAFE_AREA_TOP_PX = 24;

async function gotoList(page: Page, path: string, apiPath: string) {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes(apiPath) &&
            response.request().method() === 'GET',
    );
    await page.goto(path);
    await expectResponseOk(await listResponse);
}

async function waitForDialogSettled(
    page: Page,
    dialog: Locator,
): Promise<void> {
    await dialog.evaluate(async (element) => {
        await Promise.all(
            element
                .getAnimations({ subtree: true })
                .map((animation) => animation.finished),
        );
    });
    await page.waitForFunction(() =>
        document
            .getAnimations()
            .every((animation) => animation.playState !== 'running'),
    );
}

async function centerY(locator: Locator, label: string): Promise<number> {
    const box = await locator.boundingBox();
    expect(box, `${label} harus punya kotak`).not.toBeNull();
    return box!.y + box!.height / 2;
}

async function expectCloseAlignedWithTitle(
    dialog: Locator,
    label: string,
    closeLocator: Locator = dialog.locator('[data-slot="dialog-close"]'),
) {
    const close = closeLocator;
    const title = dialog.locator('[data-slot="dialog-title"]');
    await expect(close).toBeVisible();
    await expect(title).toBeVisible();

    await expect
        .poll(async () => {
            const closeY = await centerY(close, `tombol X ${label}`);
            const titleY = await centerY(title, `judul ${label}`);
            return Math.abs(closeY - titleY);
        })
        .toBeLessThanOrEqual(4);

    const closeBox = await close.boundingBox();
    expect(closeBox!.height, `tombol X ${label} minimal 44px`).toBeGreaterThanOrEqual(44);
    expect(closeBox!.width, `tombol X ${label} minimal 44px`).toBeGreaterThanOrEqual(44);

    const dialogBox = await dialog.boundingBox();
    expect(
        closeBox!.y - dialogBox!.y,
        `tombol X ${label} harus berada di bawah inset atas`,
    ).toBeGreaterThanOrEqual(SAFE_AREA_TOP_PX - 1);
}

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Issue #800 tombol X safe area ${viewport.width}px`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() => {
                localStorage.setItem('app_locale', 'id');
            });
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('dialog Lihat: tombol X sejajar judul di bawah inset', async ({
            page,
        }) => {
            await gotoList(page, '/approval-audit-trail', '/api/approval-audit-trail');
            const card = page.getByTestId('mobile-card').first();
            if (await card.count()) {
                await card
                    .getByTestId('mobile-card-actions')
                    .locator('button')
                    .first()
                    .click();
            } else {
                await page.locator('tbody tr').first().getByRole('button').last().click();
            }
            await page
                .getByRole('menuitem', { name: /View|Lihat/i })
                .first()
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(page, dialog);
            await page.addStyleTag({
                content: `:root{--safe-area-top:${SAFE_AREA_TOP_PX}px}`,
            });

            const footerClose = dialog.getByRole('button', {
                name: 'Tutup',
                exact: true,
            });
            await expectCloseAlignedWithTitle(dialog, 'Lihat', footerClose);

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/view-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });

        test('dialog form Tambah: tombol X sejajar judul di bawah inset', async ({
            page,
        }) => {
            await gotoList(page, '/customer-invoices', '/api/customer-invoices');
            await page
                .getByRole('button', { name: /^(Tambah|Add)$/ })
                .first()
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(page, dialog);
            await page.addStyleTag({
                content: `:root{--safe-area-top:${SAFE_AREA_TOP_PX}px}`,
            });

            await expectCloseAlignedWithTitle(dialog, 'Form');

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/form-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });

        test('dialog Filter: tombol X sejajar judul di bawah inset', async ({
            page,
        }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            await page
                .getByRole('button', { name: 'Filter', exact: true })
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(page, dialog);
            await page.addStyleTag({
                content: `:root{--safe-area-top:${SAFE_AREA_TOP_PX}px}`,
            });

            await expectCloseAlignedWithTitle(dialog, 'Filter');

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/filter-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });
    });
}
