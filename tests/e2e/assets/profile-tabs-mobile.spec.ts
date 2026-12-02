import { expect, test } from '@playwright/test';

test.use({ viewport: { width: 390, height: 844 }, colorScheme: 'dark' });

test('di mobile 390 strip tab disembunyikan dan diganti dropdown dengan target sentuh >= 44px', async ({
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

    const profileResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/assets/${asset!.ulid}/profile`) &&
            response.request().method() === 'GET',
    );
    await page.goto(`/assets/${asset!.ulid}`);
    expect((await profileResponse).status()).toBeLessThan(400);

    const tabsList = page.locator('[data-slot="tabs-list"]').first();
    await expect(tabsList).toBeHidden();

    const trigger = page.getByTestId('asset-profile-tab-select');
    await expect(trigger).toBeVisible();
    await expect(trigger).toContainText('Ringkasan');

    const triggerHeight = await trigger.evaluate(
        (el) => el.getBoundingClientRect().height,
    );
    expect(triggerHeight).toBeGreaterThanOrEqual(44);

    await trigger.click();
    await page.getByTestId('asset-profile-tab-option-movements').click();
    await expect(trigger).toContainText('Pergerakan');
    await expect(
        page.locator('[data-slot="tabs-content"][data-state="active"]'),
    ).toHaveCount(1);
});
