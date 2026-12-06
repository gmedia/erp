import { expect, test } from '@playwright/test';

import { login } from '../helpers';

const DESKTOP = { width: 1440, height: 900 };

/**
 * Membuktikan form surat jalan memanggil endpoint item SO memakai ULID (Rule 10).
 * Sebelum perbaikan, pemanggilan memakai id numerik dan selalu 404 sehingga baris item tidak pernah muncul.
 */
test.describe('Delivery Orders: pilih pesanan penjualan memuat itemnya', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('memilih SO di form menampilkan item stok dengan sisa kuantitas', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/delivery-orders');

        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        expect(token, 'token auth tersedia setelah login').toBeTruthy();

        const optionsResponse = await page.request.get(
            '/api/delivery-orders/sales-order-options',
            { headers: { Authorization: `Bearer ${token}` } },
        );
        expect(optionsResponse.ok()).toBeTruthy();

        const options = (await optionsResponse.json()) as {
            data: { ulid: string; order_number: string }[];
        };

        test.skip(
            options.data.length === 0,
            'BELUM TERBUKTI DI BROWSER: data seed tidak memiliki SO confirmed/partially_delivered (SO hanya lahir dari alur penawaran)',
        );

        const target = options.data[0];

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: /Tambah Surat Jalan/ });
        await expect(dialog).toBeVisible();

        const itemsRequest = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(
                        `/api/delivery-orders/sales-order-options/${target.ulid}/items`,
                    ) && response.status() === 200,
        );

        await dialog
            .getByRole('combobox', { name: 'Pesanan Penjualan' })
            .click();
        await page.getByRole('listitem').getByRole('button', { name: target.order_number }).click();

        await itemsRequest;

        await expect(dialog.getByRole('spinbutton').first()).toBeVisible();
    });
});
