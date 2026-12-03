import { expect, test } from '@playwright/test';
import { login } from '../helpers';
import { seedApprovedLoan, VEHICLE_LOAN_REQUEST_PATH } from './helpers';

// Issue #801: kolom konten halaman peminjaman tidak boleh menyempit mengikuti isi.
// Spec ini mandiri: membuat peminjaman sendiri (tanpa catatan review) lalu mengukur.
const CONTENT_SELECTOR = 'main > div.mx-auto';

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

for (const width of [390, 360]) {
    test(`detail peminjaman tanpa catatan review mengisi lebar ${width}px`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height: 844 });
        await login(page);

        const loanId = await seedApprovedLoan(page);
        await page.goto(`/vehicle-loans/${loanId}`);

        const content = page.locator(CONTENT_SELECTOR).first();
        await expect(content).toBeVisible();

        const main = page.locator('main').first();
        const contentBox = await content.boundingBox();
        const mainBox = await main.boundingBox();

        expect(
            contentBox?.width ?? 0,
            'lebar kontainer konten',
        ).toBeGreaterThanOrEqual(width - 32);
        expect(
            Math.abs((contentBox?.width ?? 0) - (mainBox?.width ?? 0)),
            'kontainer konten = lebar area konten (main)',
        ).toBeLessThanOrEqual(1);
    });
}

test('form pengajuan mengisi lebar 360px', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await login(page);
    await page.goto(VEHICLE_LOAN_REQUEST_PATH);

    const content = page.locator(CONTENT_SELECTOR).first();
    await expect(content).toBeVisible();
    const box = await content.boundingBox();
    expect(box?.width ?? 0).toBeGreaterThanOrEqual(360 - 32);
});
