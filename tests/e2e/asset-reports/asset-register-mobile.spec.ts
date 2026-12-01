import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

const REPORT_ROUTE = '/reports/assets/register';
const REPORT_API = '/api/reports/assets/register';
const ASSETS_ROUTE = '/assets';
const ASSETS_API = '/api/assets';

async function openReport(page: Page) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === REPORT_API,
        { timeout: 30000 },
    );
    await page.goto(REPORT_ROUTE);
    await responsePromise;
    await page.waitForFunction(
        () => {
            const cell = document.querySelector('tbody tr td');
            return Boolean(cell && (cell.textContent ?? '').trim().length > 0);
        },
        { timeout: 20000 },
    );
}

async function openAssets(page: Page) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === ASSETS_API,
        { timeout: 30000 },
    );
    await page.goto(ASSETS_ROUTE);
    await responsePromise;
}

function tableContainer(page: Page) {
    return page.locator('[data-slot="table-container"]').first();
}

function tableScroller(page: Page) {
    return tableContainer(page).locator(':scope > div').first();
}

async function expectNoPageOverflow(page: Page) {
    const metrics = await page.evaluate(() => ({
        viewport: document.documentElement.clientWidth,
        documentWidth: document.documentElement.scrollWidth,
    }));

    expect(
        metrics.documentWidth,
        'halaman tidak boleh punya geser horizontal',
    ).toBeLessThanOrEqual(metrics.viewport + 1);
}

async function expectTableScrollsLocally(page: Page) {
    const scroller = tableScroller(page);
    await expect(scroller).toBeVisible();

    const size = await scroller.evaluate((element) => ({
        scrollWidth: element.scrollWidth,
        clientWidth: element.clientWidth,
    }));
    expect(
        size.scrollWidth,
        'tabel laporan harus bisa digeser di dalam kontainer',
    ).toBeGreaterThan(size.clientWidth);

    await scroller.evaluate((element) => {
        element.scrollLeft = element.scrollWidth;
    });
    await expect
        .poll(async () => scroller.evaluate((element) => element.scrollLeft))
        .toBeGreaterThan(0);
    await scroller.evaluate((element) => {
        element.scrollLeft = 0;
    });
}

async function expectAssetsCards(page: Page) {
    await expect(page.getByTestId('mobile-card').first()).toBeVisible({
        timeout: 20000,
    });
    await expect(page.locator('table')).toHaveCount(0);
}

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Issue #747: aset di ponsel ${viewport.width}px locale id`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('Register Aset tetap tabel dengan scroll lokal tanpa geser halaman', async ({
            page,
        }) => {
            await openReport(page);

            await expect(page.locator('table')).toBeVisible();
            await expect(page.getByTestId('mobile-card')).toHaveCount(0);
            await expectNoPageOverflow(page);
            await expectTableScrollsLocally(page);
        });

        test('Daftar CRUD /assets tetap berkartu', async ({ page }) => {
            await openAssets(page);

            await expectAssetsCards(page);
            await expectNoPageOverflow(page);
        });
    });
}

test.describe('Issue #747: aset di desktop 1440 locale id', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('Register Aset tetap tabel', async ({ page }) => {
        await openReport(page);

        await expect(page.locator('table')).toBeVisible();
        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
    });

    test('Daftar CRUD /assets tetap tabel', async ({ page }) => {
        await openAssets(page);

        await expect(page.locator('table')).toBeVisible();
        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
    });
});
