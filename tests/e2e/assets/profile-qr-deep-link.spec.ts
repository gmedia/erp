import { expect, test } from '@playwright/test';

test.use({ locale: 'id-ID' });

test('profil aset menampilkan QR URL web dan QR deep link', async ({
    page,
}) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.goto('/assets');
    const adminToken = await page.evaluate(() =>
        localStorage.getItem('api_token'),
    );
    expect(adminToken, 'api_token harus ada di localStorage').toBeTruthy();

    const listResponse = await page.request.get(
        '/api/assets?search=FA-000007',
        {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${adminToken}`,
            },
        },
    );
    expect(listResponse.status()).toBeLessThan(400);
    const list = (await listResponse.json()) as {
        data: { ulid: string; asset_code: string }[];
    };
    const asset = list.data.find((a) => a.asset_code === 'FA-000007');
    expect(asset, 'aset FA-000007 hasil seed harus ada').toBeTruthy();

    // Server hanya mengisi deep link bila CAPACITOR_APP_ID dikonfigurasi.
    await page.route(`**/api/assets/${asset!.ulid}/profile`, async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as {
            asset: { data: { qrcode_deep_link: string | null } };
        };
        body.asset.data.qrcode_deep_link = `perusahaan.contoh://assets/${asset!.ulid}`;
        await route.fulfill({ response, json: body });
    });

    const profileResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/assets/${asset!.ulid}/profile`) &&
            response.request().method() === 'GET',
    );
    await page.goto(`/assets/${asset!.ulid}`);
    expect((await profileResponse).status()).toBeLessThan(400);

    await expect(page.locator('svg.qr-code-svg')).toHaveCount(1);
    await expect(page.locator('svg.qr-code-deeplink-svg')).toHaveCount(1);
    await expect(page.getByText('Web', { exact: true })).toBeVisible();
    await expect(page.getByText('Aplikasi', { exact: true })).toBeVisible();
});
