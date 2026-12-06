import { expect, test, type Page } from '@playwright/test';

import { firstId } from '../business-flows/helpers';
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

async function createQuotationViaDialog(page: Page, description: string) {
    await page.goto('/sales-quotations');
    await page.getByTestId('add-button').click();

    const dialog = page.getByRole('dialog', {
        name: /Tambah Penawaran Penjualan/,
    });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('combobox', { name: 'Pelanggan' }).click();
    await page.getByRole('listitem').first().getByRole('button').click();

    await dialog.getByRole('combobox', { name: 'Cabang' }).click();
    await page.getByRole('listitem').first().getByRole('button').click();

    await dialog.getByRole('button', { name: 'Tambah Item' }).click();

    const itemDialog = page.getByRole('dialog', { name: /Tambah Item/ });
    await expect(itemDialog).toBeVisible();
    await itemDialog.getByLabel('Deskripsi').fill(description);
    await itemDialog.getByLabel('Quantity').fill('2');
    await itemDialog.getByLabel('Unit Price').fill('500000');
    await itemDialog.getByRole('button', { name: 'Simpan' }).click();
    await expect(itemDialog).toBeHidden();

    await dialog.getByRole('button', { name: 'Tambah', exact: true }).click();
    await expect(dialog).toBeHidden();
}

test.describe('Sales Quotations page', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('halaman daftar penawaran dapat dibuka setelah login', async ({
        page,
    }) => {
        await page.goto('/sales-quotations');

        await expect(page).toHaveURL(/\/sales-quotations$/);
        await expect(page.getByRole('main')).toBeVisible();
    });

    test('membuat penawaran dengan 1 item menampilkan nomor SQ- dan aksi di tabel desktop', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        const description = `E2E Jasa Konsultasi ${Date.now()}`;

        await createQuotationViaDialog(page, description);

        const row = page.locator('tr', { hasText: 'SQ-' }).first();
        await expect(row).toBeVisible();
        await expect(
            row.getByRole('button', { name: /Actions|Aksi/i }),
        ).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('tampilan kartu di viewport 390px tanpa overflow', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await createQuotationViaDialog(page, `E2E Kartu ${Date.now()}`);

        await page.setViewportSize(MOBILE);
        await page.goto('/sales-quotations');

        const card = page.getByTestId('mobile-card').first();
        await expect(card).toBeVisible();
        await expect(card).toContainText('SQ-');
        await expectNoHorizontalOverflow(page);
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
    });

    test('data pelanggan dan cabang seed tersedia untuk penawaran', async ({
        page,
    }) => {
        const customerId = await firstId(page, '/api/customers?per_page=1');
        const branchId = await firstId(page, '/api/branches?per_page=1');

        expect(customerId).toBeGreaterThan(0);
        expect(branchId).toBeGreaterThan(0);
    });
});
