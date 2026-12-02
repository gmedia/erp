import { expect, test, type Locator, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/issue-788-mobile-fullscreen-dialogs';
mkdirSync(EVIDENCE_DIR, { recursive: true });

interface Box {
    x: number;
    y: number;
    width: number;
    height: number;
}

async function gotoList(page: Page, path: string, apiPath: string) {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes(apiPath) &&
            response.request().method() === 'GET',
    );
    await page.goto(path);
    await expectResponseOk(await listResponse);
}

async function waitForDialogSettled(dialog: Locator): Promise<void> {
    await dialog.evaluate(async (element) => {
        await Promise.all(
            element.getAnimations().map((animation) => animation.finished),
        );
    });
}

async function requireBox(locator: Locator, label: string): Promise<Box> {
    const box = await locator.boundingBox();
    expect(box, `${label} harus punya kotak`).not.toBeNull();
    return box!;
}

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Modal layar penuh ponsel #788 ${viewport.width}px`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('dialog Lihat memenuhi layar dan footer tetap di bawah', async ({
            page,
        }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            const card = page.getByTestId('mobile-card').first();
            await expect(card).toBeVisible();
            await card
                .getByTestId('mobile-card-actions')
                .locator('button')
                .first()
                .click();
            await page
                .getByRole('menuitem', { name: /View|Lihat/i })
                .first()
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(dialog);

            const box = await requireBox(dialog, 'dialog Lihat');
            expect(box.x, 'dialog Lihat mulai dari tepi kiri').toBeLessThanOrEqual(
                1,
            );
            expect(box.width, 'dialog Lihat selebar layar').toBeGreaterThanOrEqual(
                viewport.width - 1,
            );
            expect(box.height, 'dialog Lihat setinggi layar').toBeGreaterThanOrEqual(
                viewport.height - 1,
            );

            const footer = await requireBox(
                dialog.locator('[data-slot="dialog-footer"]'),
                'footer dialog Lihat',
            );
            const scroll = await requireBox(
                dialog.locator('[data-slot="view-modal-scroll"]'),
                'area scroll dialog Lihat',
            );
            expect(footer.y).toBeGreaterThanOrEqual(scroll.y + scroll.height - 1);

            await page.screenshot({
                path: `${EVIDENCE_DIR}/view-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });

        test('dialog Filter memenuhi layar', async ({ page }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            await page
                .getByRole('button', { name: 'Filter', exact: true })
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(dialog);

            const box = await requireBox(dialog, 'dialog Filter');
            expect(box.width, 'dialog Filter selebar layar').toBeGreaterThanOrEqual(
                viewport.width - 1,
            );
            expect(box.height, 'dialog Filter setinggi layar').toBeGreaterThanOrEqual(
                viewport.height - 1,
            );

            await page.screenshot({
                path: `${EVIDENCE_DIR}/filter-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });

        test('dialog form Tambah memenuhi layar', async ({ page }) => {
            await gotoList(
                page,
                '/customer-invoices',
                '/api/customer-invoices',
            );
            await page
                .getByRole('button', { name: /^(Tambah|Add)$/ })
                .first()
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(dialog);

            const box = await requireBox(dialog, 'dialog form Tambah');
            expect(box.width, 'form Tambah selebar layar').toBeGreaterThanOrEqual(
                viewport.width - 1,
            );
            expect(box.height, 'form Tambah setinggi layar').toBeGreaterThanOrEqual(
                viewport.height - 1,
            );

            await page.screenshot({
                path: `${EVIDENCE_DIR}/form-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        });

        test('dialog konfirmasi hapus tetap di tengah', async ({ page }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            const card = page.getByTestId('mobile-card').first();
            await expect(card).toBeVisible();
            await card
                .getByTestId('mobile-card-actions')
                .locator('button')
                .first()
                .click();
            await page
                .getByRole('menuitem', { name: /Hapus|Delete/i })
                .first()
                .click();

            const confirm = page.getByRole('alertdialog');
            await expect(confirm).toBeVisible();
            await waitForDialogSettled(confirm);

            const box = await requireBox(confirm, 'dialog konfirmasi');
            expect(
                box.width,
                'konfirmasi tidak boleh selebar layar',
            ).toBeLessThan(viewport.width - 1);
            expect(
                box.height,
                'konfirmasi tidak boleh setinggi layar',
            ).toBeLessThan(viewport.height - 1);
            const centerX = box.x + box.width / 2;
            const centerY = box.y + box.height / 2;
            expect(Math.abs(centerX - viewport.width / 2)).toBeLessThan(2);
            expect(Math.abs(centerY - viewport.height / 2)).toBeLessThan(2);

            await page.screenshot({
                path: `${EVIDENCE_DIR}/confirm-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');
            await expect(confirm).toBeHidden();
        });
    });
}
