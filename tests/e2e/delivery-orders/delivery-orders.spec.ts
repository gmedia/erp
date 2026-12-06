import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

async function expectNoHorizontalOverflow(page: Page) {
    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentWidth = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(
        documentWidth,
        'halaman tidak boleh geser horizontal',
    ).toBeLessThanOrEqual(viewport + 1);
}

test.describe('Delivery Orders page', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('halaman daftar surat jalan dapat dibuka setelah login', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/delivery-orders');

        await expect(page).toHaveURL(/\/delivery-orders/);
        await expect(
            page.getByTestId('add-button'),
        ).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('dialog tambah surat jalan memuat kontrol pesanan penjualan dan gudang', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/delivery-orders');
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', {
            name: /Tambah Surat Jalan/,
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Pesanan Penjualan' }),
        ).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Gudang' }),
        ).toBeVisible();

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
    });

    test('halaman daftar surat jalan tetap berkartu di ponsel tanpa geser horizontal', async ({
        page,
    }) => {
        await page.setViewportSize(MOBILE);
        await page.goto('/delivery-orders');

        await expect(page.getByTestId('add-button')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });
});
