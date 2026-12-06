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

async function addServiceItem(page: Page, description: string) {
    const dialog = page.getByRole('dialog', { name: /Tambah Pesanan Penjualan/ });
    await dialog.getByRole('button', { name: 'Tambah Item' }).click();

    const itemDialog = page.getByRole('dialog', { name: /Tambah Item/ });
    await expect(itemDialog).toBeVisible();
    await itemDialog.getByRole('combobox', { name: 'Jenis Item' }).click();
    await page.getByRole('option', { name: /Jasa|Service/ }).click();
    await itemDialog.getByLabel('Deskripsi').fill(description);
    await itemDialog.getByLabel('Quantity').fill('2');
    await itemDialog.getByLabel('Unit Price').fill('500000');
    await itemDialog.getByRole('button', { name: 'Simpan' }).click();
    await expect(itemDialog).toBeHidden();
}

async function fillHeaderAndSave(page: Page, billingMode: 'Standar' | 'Termin (Milestone)') {
    const dialog = page.getByRole('dialog', { name: /Tambah Pesanan Penjualan/ });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('combobox', { name: 'Pelanggan' }).click();
    await page.getByRole('listitem').first().getByRole('button').click();

    await dialog.getByRole('combobox', { name: 'Cabang' }).click();
    await page.getByRole('listitem').first().getByRole('button').click();

    await dialog.getByRole('combobox', { name: 'Mode Penagihan' }).click();
    await page.getByRole('option', { name: billingMode }).click();

    return dialog;
}

test.describe('Sales Orders page', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('halaman daftar pesanan dapat dibuka setelah login', async ({ page }) => {
        await page.goto('/sales-orders');

        await expect(page).toHaveURL(/\/sales-orders$/);
        await expect(page.getByRole('main')).toBeVisible();
    });

    test('membuat pesanan jasa mode standar menampilkan nomor SO- di tabel desktop', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-orders');
        await page.getByTestId('add-button').click();

        const dialog = await fillHeaderAndSave(page, 'Standar');
        await addServiceItem(page, `E2E Jasa Standar ${Date.now()}`);
        await dialog.getByRole('button', { name: 'Tambah', exact: true }).click();
        await expect(dialog).toBeHidden();

        const row = page.locator('tr', { hasText: 'SO-' }).first();
        await expect(row).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('membuat pesanan mode termin menampilkan editor jadwal termin', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-orders');
        await page.getByTestId('add-button').click();

        const dialog = await fillHeaderAndSave(page, 'Termin (Milestone)');
        await expect(
            dialog.getByRole('button', { name: 'Tambah Termin' }),
        ).toBeVisible();
    });

    test('tampilan kartu di viewport 390px tanpa overflow', async ({ page }) => {
        await page.setViewportSize(MOBILE);
        await page.goto('/sales-orders');

        await expect(page.getByRole('main')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });
});
