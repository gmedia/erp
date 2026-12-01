import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

async function openUsers(page: Page): Promise<void> {
    const response = page.waitForResponse(
        (r) =>
            new URL(r.url()).pathname === '/api/users/table' &&
            r.request().method() === 'GET',
    );
    await page.goto('/users');
    await expectResponseOk(await response);
    await expect(page.getByRole('heading', { name: 'Users' })).toBeVisible();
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

test.describe('Issue #731: daftar Pengguna sebagai kartu di ponsel', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const width of [360, 390]) {
        test(`${width}px: kartu tampil tanpa geser, email terbaca, aksi dan paginasi tetap ada`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await openUsers(page);

            const card = page.getByTestId('mobile-card').first();
            await expect(card).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expectNoHorizontalScroll(page);

            const title = (
                await card.getByTestId('mobile-card-title').innerText()
            ).trim();
            const subtitle = (
                await card.getByTestId('mobile-card-subtitle').innerText()
            ).trim();
            expect(title.length).toBeGreaterThan(0);
            expect(subtitle).toContain('@');

            await expect(
                card.getByRole('button', { name: 'Ubah Pengguna' }),
            ).toBeVisible();
            await expect(page.getByTestId('page-size-select')).toBeVisible();

            const searchResponse = page.waitForResponse(
                (r) =>
                    new URL(r.url()).pathname === '/api/users/table' &&
                    r.request().method() === 'GET' &&
                    new URL(r.url()).searchParams.get('search') === title,
            );
            await page.getByRole('searchbox').fill(title);
            await expectResponseOk(await searchResponse);

            await expect(
                page
                    .getByTestId('mobile-card-title')
                    .filter({ hasText: title })
                    .first(),
            ).toBeVisible();
            await expectNoHorizontalScroll(page);
        });
    }

    test('1280px: desktop tetap memakai tabel', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await openUsers(page);

        await expect(page.locator('table')).toBeVisible();
        await expect(page.getByTestId('user-row').first()).toBeVisible();
        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
    });

    test('360px: nama dan email panjang tidak melebarkan halaman', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 360, height: 844 });
        await page.route('**/api/users/table*', async (route) => {
            const response = await route.fetch();
            const body = await response.json();
            const first = body?.data?.[0];
            if (first) {
                first.name = `Nama Pengguna Sangat Panjang ${'A'.repeat(80)}`;
                first.email = `email.sangat.panjang.${'b'.repeat(80)}@example.com`;
                first.employee = {
                    id: first.employee?.id ?? 1,
                    name: `Karyawan ${'C'.repeat(80)}`,
                };
            }
            await route.fulfill({ response, json: body });
        });

        await openUsers(page);

        await expect(page.getByTestId('mobile-card').first()).toBeVisible();
        await expectNoHorizontalScroll(page);
    });
});
