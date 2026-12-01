import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

async function openReleases(page: Page): Promise<void> {
    const response = page.waitForResponse(
        (r) =>
            new URL(r.url()).pathname === '/api/mobile-app-releases' &&
            r.request().method() === 'GET',
    );
    await page.goto('/mobile-app-releases');
    await expectResponseOk(await response);
    await expect(
        page.getByRole('heading', { name: 'Rilis Aplikasi Mobile' }),
    ).toBeVisible();
}

async function expectNoHorizontalScroll(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const list = document.querySelector(
            '[data-testid="mobile-card-list"]',
        );
        return {
            document:
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
            list: list ? list.scrollWidth - list.clientWidth : 0,
        };
    });

    expect(overflow.document).toBeLessThanOrEqual(1);
    expect(overflow.list).toBeLessThanOrEqual(1);
}

test.describe('Issue #748: rilis aplikasi sebagai kartu di ponsel', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const width of [360, 390]) {
        test(`${width}px: kartu tampil tanpa geser, detail dan SHA-256 utuh terbaca`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await openReleases(page);

            const card = page.getByTestId('mobile-card').first();
            await expect(card).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expectNoHorizontalScroll(page);

            const title = (
                await card.getByTestId('mobile-card-title').innerText()
            ).trim();
            expect(title.length).toBeGreaterThan(0);

            await expect(
                card.locator('[data-slot="badge"]').first(),
            ).toBeVisible();

            const details = (await card.locator('dd').allInnerTexts()).map(
                (value) => value.trim(),
            );
            expect(details).toHaveLength(3);
            for (const value of details) {
                expect(value.length).toBeGreaterThan(0);
            }

            const sha = card.getByTestId('mobile-release-sha256-value');
            await expect(sha).toBeVisible();
            const shaText = (await sha.innerText()).trim();
            expect(shaText).toMatch(/^[a-f0-9]{64}$/i);

            await expect(
                card.getByTestId('mobile-release-sha256-copy'),
            ).toBeVisible();
            await expect(
                card.getByTestId('mobile-app-release-toggle'),
            ).toBeVisible();
            await expect(page.getByTestId('page-size-select')).toBeVisible();

            await expectNoHorizontalScroll(page);
        });
    }

    test('1280px: desktop tetap memakai tabel', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await openReleases(page);

        await expect(page.locator('table')).toBeVisible();
        await expect(
            page.getByTestId('mobile-app-release-row').first(),
        ).toBeVisible();
        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
    });
});
