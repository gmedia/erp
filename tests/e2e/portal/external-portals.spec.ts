import { expect, test } from '@playwright/test';
import { openPortalLogin, portalFixtures, submitPortalLogin } from './helpers';

/**
 * T5B-PR12 (#1304): portal eksternal pelanggan dan vendor.
 *
 * Data akun berasal dari `DemoExternalPortalAndBankH2hSeeder`. Spesifikasi ini membaca
 * kode perusahaan, email akun, dan kata sandi awal lewat artisan/tinker agar tidak
 * menuliskan kredensial atau kode perusahaan di dalam test.
 */

test.describe('Portal eksternal', () => {
    test('pelanggan dapat masuk dan melihat ruang kerja pelanggan', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openPortalLogin(page);
        await submitPortalLogin(
            page,
            fixtures,
            fixtures.customer.email,
            fixtures.password,
        );

        await page.waitForURL('**/portal/customer');
        await expect(page.getByTestId('portal-logout')).toBeVisible();
        await expect(page.getByRole('heading', { level: 1 })).toContainText(
            fixtures.customer.name,
        );
        await expect(
            page.getByRole('tab', { name: 'Faktur', exact: true }),
        ).toBeVisible();
    });

    test('pemasok dapat masuk dan melihat ruang kerja vendor', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openPortalLogin(page);
        await submitPortalLogin(
            page,
            fixtures,
            fixtures.vendor.email,
            fixtures.password,
        );

        await page.waitForURL('**/portal/vendor');
        await expect(
            page.getByRole('heading', { name: 'Ruang Kerja Vendor' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Pesanan Pembelian', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Tagihan Vendor', exact: true }),
        ).toBeVisible();
    });

    test('akun portal nonaktif ditolak dengan pesan yang jelas', async ({
        page,
    }) => {
        const fixtures = portalFixtures();

        await openPortalLogin(page);
        await submitPortalLogin(
            page,
            fixtures,
            fixtures.inactiveCustomer.email,
            fixtures.password,
        );

        await expect(page.getByTestId('portal-login-error')).toBeVisible();
        await expect(page.getByTestId('portal-login-error')).toContainText(
            'tidak aktif',
        );
        await expect(page).toHaveURL(/\/portal\/login$/);
    });

    test('kredensial salah tidak membuka ruang kerja', async ({ page }) => {
        const fixtures = portalFixtures();

        await openPortalLogin(page);
        await submitPortalLogin(
            page,
            fixtures,
            fixtures.customer.email,
            'kata-sandi-tidak-cocok',
        );

        await expect(page.getByTestId('portal-login-error')).toBeVisible();
        await expect(page).toHaveURL(/\/portal\/login$/);
    });
});
