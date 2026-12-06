import { expect, test, type Page } from '@playwright/test';

import { getApiToken } from '../business-flows/helpers';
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

/**
 * Spec mandiri untuk retur penjualan (T1B-PR8). Tidak bergantung pada spec lain atau urutan.
 * Semua pemanggilan API memakai ULID (Rule 10); id numerik harus ditolak.
 */
test.describe('Sales Returns page', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('halaman daftar retur penjualan dapat dibuka setelah login', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        await expect(page).toHaveURL(/\/sales-returns/);
        await expect(page.getByTestId('add-button')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('dialog tambah retur memuat kontrol surat jalan dan tanggal retur', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', {
            name: /Tambah Retur Penjualan/,
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Surat Jalan' }),
        ).toBeVisible();

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
    });

    test('memilih surat jalan memuat barang lewat endpoint ULID', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        const token = await getApiToken(page);
        const optionsResponse = await page.request.get(
            '/api/sales-returns/delivery-order-options',
            { headers: { Authorization: `Bearer ${token}` } },
        );
        expect(optionsResponse.ok()).toBeTruthy();

        const options = (await optionsResponse.json()) as {
            data: { ulid: string; delivery_number: string }[];
        };

        // Data surat jalan dispatched/delivered tidak disiapkan spec ini (lihat #845).
        // Skip eksplisit agar tidak menutupi kegagalan kontrak: tes penolakan id numerik di bawah tetap berjalan.
        test.skip(
            options.data.length === 0,
            'Tidak ada surat jalan dispatched/delivered di data seed; alur pemilihan barang dibuktikan saat data O2C tersedia.',
        );

        const target = options.data[0];

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: /Tambah Retur Penjualan/,
        });
        await expect(dialog).toBeVisible();

        const itemsRequest = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(
                        `/api/sales-returns/delivery-order-options/${target.ulid}/items`,
                    ) && response.status() === 200,
        );

        await dialog.getByRole('combobox', { name: 'Surat Jalan' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: target.delivery_number })
            .click();

        await itemsRequest;
        await expect(dialog.getByRole('spinbutton').first()).toBeVisible();
    });

    test('endpoint barang retur menolak id numerik surat jalan (URL wajib ULID)', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        const token = await getApiToken(page);
        const response = await page.request.get(
            '/api/sales-returns/delivery-order-options/1/items',
            { headers: { Authorization: `Bearer ${token}` } },
        );

        // Route key surat jalan adalah `ulid`; id numerik tidak boleh resolve (Rule 10).
        expect(response.status()).toBe(404);
    });

    test('halaman daftar retur tetap berkartu di ponsel tanpa geser horizontal', async ({
        page,
    }) => {
        await page.setViewportSize(MOBILE);
        await page.goto('/sales-returns');

        await expect(page.getByTestId('add-button')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });
});
