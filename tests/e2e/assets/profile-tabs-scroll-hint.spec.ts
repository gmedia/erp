import { expect, test } from '@playwright/test';

test.use({
    viewport: { width: 390, height: 844 },
    colorScheme: 'dark',
});

test('profil aset di 390 gelap: strip tab disembunyikan dan dropdown menampilkan tab aktif', async ({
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

    await page.goto(`/assets/${asset!.ulid}`);

    const tabsList = page.locator('[data-slot="tabs-list"]').first();
    await expect(tabsList).toBeHidden();

    const trigger = page.getByTestId('asset-profile-tab-select');
    await expect(trigger).toBeVisible();
    await expect(trigger).toContainText('Ringkasan');

    const triggerStyles = await trigger.evaluate((el) => ({
        bg: getComputedStyle(el).backgroundColor,
        fg: getComputedStyle(el).color,
    }));
    expect(triggerStyles.bg).not.toBe('rgba(0, 0, 0, 0)');
    expect(triggerStyles.fg).not.toBe(triggerStyles.bg);
});
