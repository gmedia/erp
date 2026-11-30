import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

test.describe('Issue #557: tabel mobile 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page);
    });

    async function openCards(page: Page, route: string) {
        await page.goto(route);
        await page.waitForLoadState('networkidle');
        await expect(page.getByTestId('mobile-card').first()).toBeVisible();
    }

    test('teks kartu memakai elipsis dan title berisi teks lengkap', async ({
        page,
    }) => {
        await openCards(page, '/products');

        const longText = page
            .getByTestId('mobile-card-title')
            .first()
            .locator('[title]')
            .first();
        await expect(longText).toBeVisible();

        const metrics = await longText.evaluate((el) => ({
            textOverflow: getComputedStyle(el).textOverflow,
            text: (el.textContent ?? '').trim(),
            title: el.getAttribute('title'),
        }));

        expect(metrics.textOverflow).toBe('ellipsis');
        expect(metrics.title).toBe(metrics.text);
    });

    test('tombol aksi kartu pertama terlihat tanpa gulir di /products', async ({
        page,
    }) => {
        await openCards(page, '/products');
        await assertFirstCardActionsVisible(page);
    });

    test('tombol aksi kartu pertama terlihat tanpa gulir di /purchase-orders', async ({
        page,
    }) => {
        await openCards(page, '/purchase-orders');
        await assertFirstCardActionsVisible(page);
    });
});

async function assertFirstCardActionsVisible(page: Page) {
    const action = page
        .getByTestId('mobile-card-actions')
        .first()
        .locator('button');
    await expect(action).toBeVisible();

    const { right, viewport } = await action.evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return {
            right: rect.right,
            viewport: document.documentElement.clientWidth,
        };
    });

    expect(right).toBeLessThanOrEqual(viewport);
}
